<?php

// Router for `php -S`: a minimal stand-in for GET /api/v1/ruleset.

$secret = 'fl_sig_test_secret';
$body = '{"schema_version":1,"environment":"test","version":7,"published_at":"2026-11-30T00:00:00Z","flags":{"f":{"type":"boolean","enabled":true,"killed":false,"variants":["true","false"],"off_variant":1,"rules":[],"fallthrough":{"variant":0}}}}';
$etag = '"7-fixture"';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/moved/api/v1/ruleset') {
    header('Location: http://127.0.0.1:1/api/v1/ruleset', true, 302);

    return true;
}

if ($path === '/slow/api/v1/ruleset') {
    sleep(3);
}

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fl_sdk_test') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo '{"error":{"code":"unauthorized","message":"The SDK key is missing or not recognized."}}';

    return true;
}

header('ETag: '.$etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);

    return true;
}

header('Content-Type: application/json');
header('X-Flagline-Signature: sha256='.hash_hmac('sha256', $body, $secret));
echo $body;

return true;
