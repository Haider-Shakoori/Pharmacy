<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Change temporary password - Darmaltoon</title>
</head>
<body style="font:16px system-ui;max-width:440px;margin:10vh auto;padding:20px">
    <h1>Set your own password</h1>
    <p>You must replace your temporary password before using Darmaltoon.</p>
    @if ($errors->any())
        <p style="color:red">{{ $errors->first() }}</p>
    @endif
    <form method="POST" action="{{ route('pharmacy.password.change.update') }}">
        @csrf
        @method('PUT')
        <label>Temporary password<input style="display:block;width:100%;margin:8px 0 18px" type="password" name="current_password" required autocomplete="current-password"></label>
        <label>New password (12+ characters)<input style="display:block;width:100%;margin:8px 0 18px" type="password" name="password" required minlength="12" autocomplete="new-password"></label>
        <label>Confirm new password<input style="display:block;width:100%;margin:8px 0 18px" type="password" name="password_confirmation" required autocomplete="new-password"></label>
        <button type="submit">Change password</button>
    </form>
</body>
</html>
