"""Issue one synthetic recovery via a real loopback HTTPS Platform session."""

import base64
from contextlib import closing
from html.parser import HTMLParser
import hashlib
import http.client
from http.cookies import SimpleCookie
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import secrets
import socket
import sqlite3
import ssl
import subprocess
import tempfile
import threading
import time
from urllib.parse import urlencode, unquote


HOST = "desktop-licensing-staging.darmaltoon.test"
LOGIN = "/login"
RECOVERY = "/__staging/desktop-recovery"
DENIAL = "/api/__staging/desktop-refresh-denial"
SESSION = "darmaltoon_recovery_rehearsal"


def check(condition, message):
    if not condition:
        raise RuntimeError(message)


class LoginToken(HTMLParser):
    token = None

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == "input" and attrs.get("name") == "_token":
            self.token = attrs.get("value")


class LoopbackHttps(http.client.HTTPSConnection):
    def connect(self):
        raw = socket.create_connection(("127.0.0.1", self.port), self.timeout)
        self.sock = self._context.wrap_socket(raw, server_hostname=HOST)


def start_server(certificate, key, backend):
    class Proxy(BaseHTTPRequestHandler):
        def log_message(self, *_args):
            pass

        def forward(self):
            if self.path not in (LOGIN, RECOVERY, DENIAL) or self.headers.get("Host") != f"{HOST}:{self.server.server_port}":
                self.send_error(404)
                return
            length = int(self.headers.get("Content-Length", 0))
            if length < 0 or length > 32768:
                self.send_error(413)
                return
            outgoing = {
                name: self.headers[name]
                for name in ("Host", "Accept", "Cookie", "Content-Type", "X-CSRF-TOKEN", "X-XSRF-TOKEN", "Authorization")
                if name in self.headers
            }
            with closing(http.client.HTTPConnection("127.0.0.1", backend, timeout=8)) as connection:
                connection.request(self.command, self.path, self.rfile.read(length) if length else None, outgoing)
                reply = connection.getresponse()
                content = reply.read()
                self.send_response(reply.status)
                for name, value in reply.getheaders():
                    if name.lower() in ("set-cookie", "location", "cache-control", "content-type"):
                        self.send_header(name, value)
                self.send_header("Content-Length", str(len(content)))
                self.end_headers()
                self.wfile.write(content)

        do_GET = forward
        do_POST = forward

    server = ThreadingHTTPServer(("127.0.0.1", 0), Proxy)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.minimum_version = ssl.TLSVersion.TLSv1_2
    tls.load_cert_chain(certificate, key)
    server.socket = tls.wrap_socket(server.socket, server_side=True)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    return server


def exercise(port, ca, fixture, database):
    trust = ssl.create_default_context(cafile=str(ca))
    cookies = {}

    def request(method, path, payload=None, headers=None):
        sent_headers = {"Host": f"{HOST}:{port}", "Accept": "application/json"}
        sent_headers.update(headers or {})
        if cookies:
            sent_headers["Cookie"] = "; ".join(f"{name}={value}" for name, value in cookies.items())
        with closing(LoopbackHttps(HOST, port=port, context=trust, timeout=10)) as conn:
            conn.request(method, path, payload, sent_headers)
            response = conn.getresponse()
            content = response.read()
            for name, value in response.getheaders():
                if name.lower() == "set-cookie":
                    received = SimpleCookie()
                    received.load(value)
                    for cookie in (SESSION, "XSRF-TOKEN"):
                        if cookie in received:
                            check(bool(received[cookie]["secure"]), "Expected secure session and CSRF cookies.")
                            cookies[cookie] = received[cookie].coded_value
            return response.status, response.headers, content

    command = fixture["command"]
    payload = json.dumps({**command, "password": fixture["password"]})
    content_type = {"Content-Type": "application/json"}
    denial_body = json.dumps({"device_id": command["device"]})
    denial_headers = {**content_type, "Authorization": "Bearer " + command["old_lease"]}
    unscoped, _, _ = request("POST", DENIAL, denial_body, content_type)
    check(unscoped == 401, f"Expected an unscoped denial refusal: HTTP {unscoped}.")
    healthy, _, _ = request("POST", DENIAL, denial_body, denial_headers)
    check(healthy == 409, f"Healthy candidate did not refuse signed denial: HTTP {healthy}.")

    # Flip only the artificial fixture activation, then restore it before
    # testing recovery. This section runs inside the checked disposable DB.
    def set_revoked(value):
        with closing(sqlite3.connect(database)) as db, db:
            changed = db.execute("UPDATE license_activations SET revoked_at = ? WHERE id = ?",
                                 (value, fixture["activation_id"])).rowcount
            check(changed == 1, "The disposable Windows activation was unavailable.")

    set_revoked(time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(fixture["first_verified_at"])))
    try:
        code, headers, body = request("POST", DENIAL, denial_body, denial_headers)
        check(code == 403 and "no-store" in headers.get("Cache-Control", ""),
              f"The revoked fixture did not return a private signed denial: HTTP {code}.")
        denied = json.loads(body)
        check(denied == {"signed_denial": command["denial"]}, "The denial response did not preserve exact signed evidence.")
        code, _, repeated = request("POST", DENIAL, denial_body, denial_headers)
        check(code == 403 and repeated == body, "Signed denial retry did not preserve exact response bytes.")
    finally:
        set_revoked(None)
    print("Loopback HTTPS signed denial of revoked Windows fixture and exact retry passed.")

    status, _, login_page = request("GET", LOGIN, headers={"Accept": "text/html"})
    check(status == 200 and SESSION in cookies, f"Platform sign-in did not open: HTTP {status}.")
    login_token = LoginToken()
    login_token.feed(login_page.decode("utf-8"))
    check(bool(login_token.token), "The real login form did not issue a CSRF token.")
    guest, _, _ = request("POST", RECOVERY, payload, {**content_type, "X-CSRF-TOKEN": login_token.token})
    check(guest == 401, f"Expected the guest to be rejected: HTTP {guest}.")

    sessions = database.parents[2] / "framework/sessions"

    def session_ids():
        return {file.name for file in sessions.iterdir() if file.is_file() and len(file.name) == 40 and file.name.isalnum()}

    pre_login_ids = session_ids()
    check(len(pre_login_ids) == 1, "The fixture did not persist exactly one anonymous session.")
    status, headers, _ = request("POST", LOGIN, urlencode({
        "_token": login_token.token, "email": fixture["email"], "password": fixture["password"],
    }), {"Content-Type": "application/x-www-form-urlencoded"})
    check(status == 302 and headers.get("Location", "").rstrip("/") == f"https://{HOST}:{port}",
          f"Real Platform sign-in did not redirect as expected: HTTP {status}.")
    post_login_ids = session_ids()
    check(len(post_login_ids) == 1 and pre_login_ids.isdisjoint(post_login_ids),
          "Platform sign-in did not replace the persisted anonymous session.")
    check("XSRF-TOKEN" in cookies, "No post-login CSRF cookie was issued.")
    missing, _, _ = request("POST", RECOVERY, payload, content_type)
    check(missing == 419, f"Expected missing CSRF to be rejected: HTTP {missing}.")
    signed_headers = {**content_type, "X-XSRF-TOKEN": unquote(cookies["XSRF-TOKEN"].strip('"'))}
    status, headers, content = request("POST", RECOVERY, payload, signed_headers)
    check(status == 200 and "no-store" in headers.get("Cache-Control", ""),
          f"Recovery did not produce an uncached proof: HTTP {status}.")
    reply = json.loads(content)
    check(set(reply) == {"recovery_proof"}, "Recovery returned fields beyond the intended proof.")
    # Re-read the current CSRF cookie before retrying; the byte-exact proof must be reused.
    signed_headers["X-XSRF-TOKEN"] = unquote(cookies["XSRF-TOKEN"].strip('"'))
    retry, _, again = request("POST", RECOVERY, payload, signed_headers)
    check(retry == 200 and content == again, f"Retry failed to return the same proof: HTTP {retry}.")

    with closing(sqlite3.connect(f"file:{database}?mode=ro", uri=True)) as db:
        actor = db.execute("SELECT id, last_login_at FROM platform_admins").fetchone()
        event = db.execute(
            "SELECT authority_revision, denial_revision, authority_reference_id, recorded_at_epoch "
            "FROM desktop_recovery_authority_events"
        ).fetchall()
    check(actor[0] == fixture["admin_id"] and bool(actor[1]), "The fixture did not record a real Platform login.")
    check(len(event) == 1 and event[0][:3] == (2, 1, fixture["admin_id"]), "Recovery issued more than one revision.")
    print("HTTPS login, session rotation, guest/CSRF refusal, signed recovery and byte-identical retry passed.")
    return {
        "public_key": fixture["public_key"],
        "first_verified_at": fixture["first_verified_at"],
        "verified_at": event[0][3],
        "device": command["device"],
        "old_lease": command["old_lease"],
        "denial": denied["signed_denial"],
        "replacement": command["replacement"],
        "proof": reply["recovery_proof"],
    }


def main():
    check(os.environ.get("GITHUB_ACTIONS") == "true" and os.environ.get("RUNNER_ENVIRONMENT") == "github-hosted",
          "This rehearsal runs only on the disposable hosted runner.")
    root = Path.cwd().resolve()
    database = root / "storage/app/private/desktop-recovery-staging.sqlite"
    check(not database.exists() and not database.is_symlink(), "Refusing to use an existing fixture database.")
    database.parent.mkdir(parents=True, exist_ok=True)
    env = {
        **os.environ, "DARMALTOON_DISPOSABLE_REHEARSAL": "1", "APP_ENV": "staging",
        "APP_DEBUG": "false", "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
        "CENTRAL_DB_CONNECTION": "sqlite", "CENTRAL_DB_URL": "", "CENTRAL_DB_DATABASE": str(database),
        "DB_CONNECTION": "sqlite", "DB_URL": "", "DB_DATABASE": str(database),
        "PHARMACY_PLATFORM_DOMAIN": HOST, "PHARMACY_PLATFORM_PATH_PREFIX": "",
        "SESSION_DRIVER": "file", "SESSION_COOKIE": SESSION, "SESSION_SECURE_COOKIE": "true",
        "SESSION_DOMAIN": "", "CACHE_STORE": "file", "LOG_CHANNEL": "null", "DESKTOP_RECOVERY_STAGING_ENABLED": "false",
    }
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix="darmaltoon-https-") as temp:
        directory = Path(temp)
        cert, key = directory / "cert.pem", directory / "key.pem"
        subprocess.run([
            "openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
            "-subj", f"/CN={HOST}", "-addext", f"subjectAltName=DNS:{HOST}",
            "-keyout", str(key), "-out", str(cert),
        ], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        seed = subprocess.run(["php", "tests/Support/SeedDesktopRecoveryHttpsFixture.php"],
                              env=env, capture_output=True, check=False)
        check(seed.returncode == 0, "The private PHP fixture bootstrap failed.")
        fixture = json.loads(seed.stdout)
        check(fixture["host"] == HOST, "The fixture host is not the isolated HTTPS host.")
        env.update({
            "DESKTOP_RECOVERY_STAGING_ENABLED": "true", "APP_URL": f"https://{HOST}",
            "DESKTOP_DENIAL_STAGING_ENABLED": "true",
            "DESKTOP_DENIAL_STAGING_LEASE_SHA256": hashlib.sha256(fixture["command"]["old_lease"].encode("ascii")).hexdigest(),
            "DESKTOP_RECOVERY_STAGING_ADMIN_ID": fixture["admin_id"],
            "DESKTOP_RECOVERY_STAGING_TENANT_ID": fixture["tenant_id"],
            "DESKTOP_RECOVERY_STAGING_ACTIVATION_ID": fixture["activation_id"],
            "DESKTOP_RECOVERY_STAGING_REVIEW_DIGEST": fixture["command"]["review_digest"],
            "LICENSE_SIGNING_PRIVATE_KEY_B64": fixture["private_key"],
            "LICENSE_SIGNING_PUBLIC_KEY_B64": fixture["public_key"],
            "DARMALTOON_REHEARSAL_PUBLIC": str(root / "public/index.php"),
        })
        router = directory / "router.php"
        router.write_text("""<?php
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    return;
}
// Trusted loopback bridge terminates real TLS. Never accept an HTTPS header from the caller.
$_SERVER['HTTPS'] = 'on';
require getenv('DARMALTOON_REHEARSAL_PUBLIC');
""", encoding="utf-8")
        with closing(socket.socket()) as reservation:
            reservation.bind(("127.0.0.1", 0))
            backend = reservation.getsockname()[1]
        with subprocess.Popen(["php", "-S", f"127.0.0.1:{backend}", str(router)],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as php:
            try:
                for _ in range(80):
                    check(php.poll() is None, "The loopback PHP server exited.")
                    try:
                        with closing(socket.create_connection(("127.0.0.1", backend), 0.2)):
                            break
                    except OSError:
                        time.sleep(0.1)
                else:
                    raise RuntimeError("The loopback PHP server did not start.")
                server = start_server(cert, key, backend)
                try:
                    vector = exercise(server.server_port, cert, fixture, database)
                finally:
                    server.shutdown()
                    server.server_close()
            finally:
                php.terminate()
                php.wait(timeout=10)
    vector_path = Path(os.environ["RUNNER_TEMP"]) / "darmaltoon-https-recovery-vector.json"
    with vector_path.open("x", encoding="utf-8") as file:
        json.dump(vector, file)


if __name__ == "__main__":
    main()
