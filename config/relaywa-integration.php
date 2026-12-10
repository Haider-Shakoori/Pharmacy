<?php

return [
    'url' => env('RELAYWA_API_URL', 'https://relaywa.com'),
    'session_id' => env('RELAYWA_SESSION_ID'),
    'api_token' => env('RELAYWA_SESSION_API_TOKEN'),
    'invitation_enabled' => env('RELAYWA_INVITATIONS_ENABLED', false),
];
