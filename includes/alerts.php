<?php

declare(strict_types=1);

function alert_email(): string
{
    $email = (string) setting_get('alert_email', '');
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function alert_send(string $subject, string $body): bool
{
    $to = alert_email();
    if ($to === '') {
        return false;
    }
    $host = preg_replace('/^www\.|:\d+$/', '', strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')));
    $from = (string) (scout_config()['alert_from'] ?? '') ?: 'clothing-scout@' . $host;
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        job_log_failure('email', 'Not sent: set alert_from in config.php.');
        return false;
    }
    $sent = mail($to, $subject, chunk_split(base64_encode($body)), [
        'From' => 'Clothing scout <' . $from . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ]);
    if (!$sent) {
        job_log_failure('email', 'The server did not accept the email: ' . $subject);
    }
    return $sent;
}

/** Save the address, or clear it. Returns a message for the page. */
function alert_save(string $email): string
{
    $email = trim($email);
    if ($email === '') {
        setting_set('alert_email', '');
        return 'Price drop emails are off.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'That email address does not look right.';
    }
    setting_set('alert_email', $email);
    return alert_send('Price drop emails are on', "You'll get an email after the weekly check, but only when something on your Shortlist has come down.\n")
        ? 'Price drop emails are on. A test email is on its way.'
        : 'Address saved, but the test email could not be sent from this server.';
}

/** Items below both their saved price and the last price emailed about. */
function alert_drops(): array
{
    $rows = db()->query("SELECT s.id, s.title, s.brand, s.url, s.currency, COALESCE(s.saved_price, s.price) AS saved, p.price AS now,
            p.sizes_json, p.product_type
        FROM suggestions s JOIN products p ON p.url = s.url
        WHERE s.status = 'yes' AND p.price IS NOT NULL AND (p.available IS NULL OR p.available = 1) AND p.check_status = ''
        AND p.price < COALESCE(s.saved_price, s.price) - 0.009
        AND p.price < COALESCE(s.alerted_price, s.saved_price, s.price) - 0.009
        ORDER BY (COALESCE(s.saved_price, s.price) - p.price) DESC")->fetchAll();
    return array_values(array_filter($rows, fn($row) => size_fit($row) !== false));
}

/** Email new price drops, if there are any. Returns how many were sent. */
function alert_send_drops(): int
{
    $drops = alert_email() !== '' ? alert_drops() : [];
    if (!$drops) {
        return 0;
    }
    $lines = [];
    foreach ($drops as $row) {
        $name = trim((string) $row['title']);
        if ($row['brand'] && mb_stripos($name, (string) $row['brand']) === false) {
            $name = $row['brand'] . ': ' . $name;
        }
        $lines[] = $name . "\n" . 'Now ' . money((float) $row['now'], $row['currency']) . ', was ' . money((float) $row['saved'], $row['currency'])
            . ' when you saved it' . (size_fit($row) === true ? '. In stock in your size.' : '.') . "\n" . $row['url'];
    }
    $count = count($drops);
    $subject = $count === 1 ? 'Something on your Shortlist has come down' : $count . ' things on your Shortlist have come down';
    if (!alert_send($subject, implode("\n\n", $lines) . "\n")) {
        return 0;
    }
    $mark = db()->prepare('UPDATE suggestions SET alerted_price = ? WHERE id = ?');
    foreach ($drops as $row) {
        $mark->execute([$row['now'], $row['id']]);
    }
    return $count;
}
