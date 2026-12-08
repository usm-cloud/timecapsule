<?php
// E-mail about capsules.
//
// With MAIL_FROM set, mail_send() sends a real e-mail through Amazon SES. Without it (local
// Docker) the e-mail is simulated: the request waits MAIL_DELAY_SECONDS, like a slow mail server.
// Either way a row goes to the "notifications" table, which is shown on the Notifications page.

// Write one notification row directly (no delay, no e-mail).
function notify_insert(int $capsuleId, int $userId, string $recipient, string $message): void
{
    db_query(
        'INSERT INTO notifications (capsule_id, user_id, recipient, message) VALUES (?, ?, ?, ?)',
        [$capsuleId, $userId, $recipient, $message]
    );
}

// Send an e-mail about a capsule to $recipient and record it on the Notifications page.
// Returns false if SES did not accept the e-mail. The notification row is written anyway.
function mail_send(array $capsule, string $recipient, string $message): bool
{
    $from = config('MAIL_FROM');
    if ($from === null) {
        $delaySeconds = (float) config('MAIL_DELAY_SECONDS', '3');
        if ($delaySeconds > 0) {
            usleep((int) ($delaySeconds * 1_000_000)); // pretend we talk to a slow mail server
        }
        $sent = true;
    } else {
        $sent = ses_send($from, $recipient, $message);
    }

    notify_insert((int) $capsule['id'], (int) $capsule['user_id'], $recipient, $message);
    return $sent;
}

function ses_send(string $from, string $recipient, string $message): bool
{
    try {
        // No access keys: the SDK takes them from the instance role (policy timecapsule-dev-app-ses).
        $client = new Aws\SesV2\SesV2Client(['region' => config('AWS_REGION', 'eu-central-1')]);
        $client->sendEmail([
            'FromEmailAddress' => $from,
            'Destination' => ['ToAddresses' => [$recipient]],
            'Content' => ['Simple' => [
                'Subject' => ['Data' => 'TimeCapsule: ' . $message, 'Charset' => 'UTF-8'],
                'Body' => ['Text' => ['Data' => $message, 'Charset' => 'UTF-8']],
            ]],
        ]);
        return true;
    } catch (Exception $e) {
        // A broken e-mail must not break sealing or opening a capsule. The error goes to the
        // PHP-FPM log, where the admin can find it.
        error_log('SES send to ' . $recipient . ' failed: ' . $e->getMessage());
        return false;
    }
}
