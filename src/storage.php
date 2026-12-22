<?php
declare(strict_types=1);

function requiredEnv(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException("Missing configuration: $name");
    }
    return $value;
}

function connectDb(): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        requiredEnv('DB_HOST'), (int)(getenv('DB_PORT') ?: 3306), requiredEnv('DB_NAME'));
    return new PDO($dsn, requiredEnv('DB_USER'), requiredEnv('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ]);
}

function saveContact(PDO $db, string $key, array $fields, string $ip): array
{
    $id = bin2hex(random_bytes(16));
    $db->beginTransaction();
    try {
        // The unique key serializes competing submissions, including across PHP workers.
        $insert = $db->prepare('INSERT INTO contacts (id, request_key, name, email, message)
            VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id');
        $insert->execute([$id, $key, $fields['name'], $fields['email'], $fields['message']]);
        $find = $db->prepare('SELECT id, name, email, message FROM contacts WHERE request_key = ? FOR UPDATE');
        $find->execute([$key]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Unexpected receipt collision');
        }
        $created = $row['id'] === $id;
        if (!$created && ($row['name'] !== $fields['name'] || $row['email'] !== $fields['email']
            || $row['message'] !== $fields['message'])) {
            $db->rollBack();
            return [409, ['error' => 'key_conflict']];
        }
        if ($created) {
            $now = time();
            $slot = intdiv($now, 60);
            $client = hash_hmac('sha256', $ip, requiredEnv('RATE_SECRET'), true);
            $bucket = $db->prepare('INSERT INTO submission_limits (client_key, minute_slot)
                VALUES (?, ?) ON DUPLICATE KEY UPDATE used = used');
            $bucket->execute([$client, $slot]);
            $debit = $db->prepare('UPDATE submission_limits SET used = used + 1
                WHERE client_key = ? AND minute_slot = ? AND used < 5');
            $debit->execute([$client, $slot]);
            if ($debit->rowCount() !== 1) {
                $db->rollBack();
                return [429, ['error' => 'rate_limited', 'retry_after' => 60 - ($now % 60)]];
            }
            $db->prepare('INSERT INTO mail_previews (contact_id) VALUES (?)')->execute([$id]);
        }
        $db->commit();
        return [$created ? 201 : 200, [
            'id' => $row['id'], 'replayed' => !$created, 'delivery' => 'simulated',
        ]];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
