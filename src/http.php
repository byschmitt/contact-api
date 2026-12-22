<?php
declare(strict_types=1);

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function readContact(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json') {
        respond(415, ['error' => 'json_required']);
    }
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) {
        respond(413, ['error' => 'body_too_large']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if ($raw === false || strlen($raw) > 16384) {
        respond(413, ['error' => 'body_too_large']);
    }
    try {
        $body = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        respond(400, ['error' => 'invalid_json']);
    }
    if (!is_object($body)) {
        respond(400, ['error' => 'object_required']);
    }
    $key = strtolower(trim($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $key)) {
        respond(400, ['error' => 'invalid_idempotency_key']);
    }
    $errors = [];
    $fields = [];
    foreach (['name' => [2,80], 'email' => [3,254], 'message' => [10,2000]] as $field => [$min,$max]) {
        $value = $body->$field ?? null;
        if (!is_string($value)) {
            $errors[$field] = 'required';
            continue;
        }
        $value = preg_replace('/^\s+|\s+$/u', '', str_replace(["\r\n", "\r"], "\n", $value));
        $length = preg_match_all('/./us', $value);
        if ($length < $min || $length > $max) {
            $errors[$field] = 'invalid_length';
        } elseif (preg_match('/[\x00-\x09\x0b-\x1f\x7f]/', $value)
            || ($field !== 'message' && str_contains($value, "\n"))) {
            $errors[$field] = 'invalid_characters';
        } elseif ($field === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $errors[$field] = 'invalid_email';
        }
        $fields[$field] = $value;
    }
    if (array_diff(array_keys((array) $body), ['name','email','message','website'])) {
        $errors['body'] = 'unknown_fields';
    }
    if (property_exists($body, 'website') && $body->website !== '') {
        $errors['website'] = 'must_be_empty';
    }
    if ($errors) {
        respond(422, ['error' => 'validation_failed', 'fields' => $errors]);
    }
    return [$key, $fields];
}
