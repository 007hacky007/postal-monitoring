<?php

require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

class PostalMonitor
{
    private $db;
    public $config;  // Made public to access from CLI
    private $stateFile;

    private const DIGEST_LIMIT = 200;

    private const FAILURE_COLUMNS = "
            SELECT
                d.id,
                d.message_id,
                d.status,
                d.code,
                d.output,
                d.details,
                d.timestamp,
                m.rcpt_to,
                m.mail_from,
                m.subject,
                m.scope,
                m.timestamp AS message_timestamp,
                m.credential_id,
                m.bounce,
                m.bounce_for_id,
                m.raw_table,
                m.raw_headers_id
            FROM deliveries d
            JOIN messages m ON d.message_id = m.id";

    public function __construct($configFile = null)
    {
        $this->loadConfig($configFile);
        $this->connectDatabase();
        $this->stateFile = $this->config['monitoring']['state_file_path'] ?? './last_checked_delivery_id';
    }

    private function loadConfig($configFile = null)
    {
        // Try different config file locations
        $configFiles = [
            $configFile,
            '/etc/postal-monitor/config.ini',
            __DIR__ . '/config.ini'
        ];
        
        $configPath = null;
        foreach ($configFiles as $file) {
            if ($file && file_exists($file)) {
                $configPath = $file;
                break;
            }
        }
        
        if (!$configPath) {
            die("Configuration file not found. Please check config.ini exists.\n");
        }
        
        $this->config = parse_ini_file($configPath, true);
        if ($this->config === false) {
            die("Failed to parse configuration file: $configPath\n");
        }
        
        // Validate required sections
        $required = ['database', 'smtp', 'notifications', 'monitoring'];
        foreach ($required as $section) {
            if (!isset($this->config[$section])) {
                die("Missing required configuration section: $section\n");
            }
        }
    }

    private function log($message, $isError = false)
    {
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[$timestamp] $message\n";
        
        if ($isError) {
            // Write to stderr for errors
            fwrite(STDERR, $logMessage);
        } else {
            // Write to stdout for normal messages
            echo $logMessage;
        }
    }

    private function connectDatabase()
    {
        try {
            $dbConfig = $this->config['database'];
            $dsn = "mysql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['name']};charset=utf8mb4";
            $this->db = new PDO($dsn, $dbConfig['user'], $dbConfig['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
            $this->log("Connected to database successfully");
        } catch (PDOException $e) {
            $errorMsg = "Database connection failed: " . $e->getMessage();
            $this->log($errorMsg, true);
            die("$errorMsg\n");
        }
    }

    private function getLastCheckedDeliveryId()
    {
        if (file_exists($this->stateFile)) {
            return intval(trim(file_get_contents($this->stateFile)));
        }
        return 0;
    }

    private function saveLastCheckedDeliveryId($id)
    {
        file_put_contents($this->stateFile, $id);
    }

    public function checkForFailedDeliveries()
    {
        $lastCheckedId = $this->getLastCheckedDeliveryId();
        
        $this->log("Checking for failed deliveries since ID: $lastCheckedId");

        // Query for failed deliveries that are newer than our last check
        // Exclude emails sent by the monitor itself to prevent notification loops
        $monitorFromEmail = $this->config['notifications']['from_email'];
        $sql = self::FAILURE_COLUMNS . "
            WHERE d.id > :last_checked_id
            AND d.status NOT IN ('Sent', 'SoftFail')
            AND m.scope = 'outgoing'
            AND m.mail_from != :monitor_from_email
            ORDER BY d.id ASC
        ";

        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                'last_checked_id' => $lastCheckedId,
                'monitor_from_email' => $monitorFromEmail,
            ]);
            $failures = $stmt->fetchAll();

            if (empty($failures)) {
                $this->log("No new delivery failures found");
                return;
            }

            $this->log("Found " . count($failures) . " new delivery failure(s)");

            foreach ($failures as $failure) {
                $this->sendNotification($failure);
                $this->saveLastCheckedDeliveryId($failure['id']);
                
                // Add small delay between emails to avoid overwhelming SMTP server
                if (count($failures) > 1) {
                    sleep(1);
                }
            }

        } catch (PDOException $e) {
            $this->log("Database error: " . $e->getMessage(), true);
        }
    }

    private function createMailer()
    {
        $smtpConfig = $this->config['smtp'];
        $testingConfig = $this->config['testing'] ?? [];
        $mail = new PHPMailer(true);
        $mail->CharSet = PHPMailer::CHARSET_UTF8;

        // Enable verbose SMTP logging if configured
        if (filter_var($testingConfig['verbose_smtp_logging'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $mail->SMTPDebug = 2; // Show client -> server messages
            $mail->Debugoutput = function($str, $level) {
                $this->log("SMTP DEBUG ($level): " . trim($str));
            };
        }
        
        // Server settings
        $mail->isSMTP();
        $mail->Host = $smtpConfig['host'];
        $mail->SMTPAuth = !empty($smtpConfig['user']);
        $mail->Username = $smtpConfig['user'];
        $mail->Password = $smtpConfig['password'];
        $mail->SMTPSecure = filter_var($smtpConfig['use_tls'], FILTER_VALIDATE_BOOLEAN) ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port = $smtpConfig['port'];

        // SSL verification settings
        if (filter_var($smtpConfig['skip_ssl_verification'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $mail->SMTPOptions = array(
                'ssl' => array(
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true
                )
            );
        }

        return $mail;
    }

    private function sendReport($report, $recipient)
    {
        $mail = $this->createMailer();
        $mail->setFrom($this->config['notifications']['from_email'], 'Postal Monitor');
        $mail->addAddress($recipient);
        $mail->isHTML(true);
        $mail->Subject = $report['subject'];
        $mail->Body = $this->renderHtml($report);
        $mail->AltBody = $this->renderText($report);
        $mail->send();
    }

    private function sendNotification($failure)
    {
        $this->log("Attempting to send notification for delivery ID: {$failure['id']}");
        try {
            $this->sendReport($this->buildReport($failure), $this->config['notifications']['email']);
            $this->log("SUCCESS: Notification sent for delivery ID: {$failure['id']}");
        } catch (Exception $e) {
            $this->log("ERROR: Failed to send notification for delivery ID: {$failure['id']} - " . $e->getMessage(), true);
        }

        // The sender gets a separate, shorter email without the technical details
        $sender = $this->senderToNotify($failure);
        if ($sender === null) {
            return;
        }
        try {
            $this->sendReport($this->buildSenderReport($failure), $sender);
            $this->log("SUCCESS: Sender $sender notified about delivery ID: {$failure['id']}");
        } catch (Exception $e) {
            $this->log("ERROR: Failed to notify sender $sender about delivery ID: {$failure['id']} - " . $e->getMessage(), true);
        }
    }

    public function sendTestEmail()
    {
        $this->log("=== POSTAL MONITOR TEST MODE ===");
        $this->log("Sending test email to verify SMTP configuration...");
        
        $mail = $this->createMailer();

        try {
            $smtpConfig = $this->config['smtp'];
            $notifConfig = $this->config['notifications'];
            $this->log("SMTP Configuration:");
            $this->log("  Host: {$smtpConfig['host']}");
            $this->log("  Port: {$smtpConfig['port']}");
            $this->log("  Username: {$smtpConfig['user']}");
            $this->log("  TLS: " . (filter_var($smtpConfig['use_tls'], FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No'));
            $this->log("  Skip SSL Verification: " . (filter_var($smtpConfig['skip_ssl_verification'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No'));
            $this->log("  From: {$notifConfig['from_email']}");
            $this->log("  To: {$notifConfig['email']}");

            // Recipients
            $mail->setFrom($notifConfig['from_email'], 'Postal Monitor Test');
            $mail->addAddress($notifConfig['email']);

            // Content
            $mail->isHTML(true);
            $mail->Subject = "Postal Monitor - Test Email Configuration";
            
            $timestamp = date('Y-m-d H:i:s');
            $htmlBody = "
            <h2>Postal Monitor Test Email</h2>
            <p><strong>This is a test email from your Postal Monitor system.</strong></p>
            
            <h3>Test Details:</h3>
            <ul>
                <li><strong>Timestamp:</strong> {$timestamp}</li>
                <li><strong>SMTP Host:</strong> {$smtpConfig['host']}:{$smtpConfig['port']}</li>
                <li><strong>From Address:</strong> {$notifConfig['from_email']}</li>
                <li><strong>To Address:</strong> {$notifConfig['email']}</li>
                <li><strong>TLS Enabled:</strong> " . (filter_var($smtpConfig['use_tls'], FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No') . "</li>
            </ul>
            
            <p><strong>If you receive this email, your SMTP configuration is working correctly!</strong></p>
            
            <p><em>This was a test message sent by the Postal Monitor configuration test.</em></p>
            ";
            
            $mail->Body = $htmlBody;
            $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody));

            $this->log("Attempting to send test email...");
            $mail->send();
            $this->log("SUCCESS: Test email sent successfully!");
            $this->log("Check your inbox at {$notifConfig['email']} for the test message.");
            $this->log("=== TEST COMPLETED SUCCESSFULLY ===");
            return true;

        } catch (Exception $e) {
            $this->log("ERROR: Test email failed - " . $e->getMessage(), true);
            $this->log("SMTP Error Info: " . $mail->ErrorInfo, true);
            $this->log("=== TEST FAILED ===", true);
            return false;
        }
    }

    /**
     * Address of the sender who should be told about the failure, or null.
     * Bounces are created by Postal, so their "sender" never sent anything.
     * Postal does not verify the envelope sender, so only known domains are notified.
     */
    private function senderToNotify($failure)
    {
        $notifConfig = $this->config['notifications'];
        $sender = trim($failure['mail_from'] ?? '');
        if (!filter_var($notifConfig['notify_sender'] ?? true, FILTER_VALIDATE_BOOLEAN)
            || (int) $failure['bounce'] === 1
            || !filter_var($sender, FILTER_VALIDATE_EMAIL)
            || strcasecmp($sender, $notifConfig['email']) === 0) {
            return null;
        }

        $allowed = $notifConfig['sender_domains'] ?? $this->domainOf($notifConfig['from_email']);
        $allowed = array_map('trim', explode(',', strtolower($allowed)));
        return in_array($this->domainOf($sender), $allowed, true) ? $sender : null;
    }

    private function domainOf($address)
    {
        return strtolower(substr(strrchr($address, '@') ?: '', 1));
    }

    /** Short report for the sender: no credential, server or routing details. */
    private function buildSenderReport($failure)
    {
        return [
            'subject' => "[Postal] Your email to {$failure['rcpt_to']} was not delivered",
            'title' => 'Your email was not delivered',
            'summary' => ["Your email to {$failure['rcpt_to']} could not be delivered."],
            'sections' => [
                'Email' => [
                    'To' => $failure['rcpt_to'],
                    'Subject' => $failure['subject'],
                    'Sent' => $this->formatTime($failure['message_timestamp']),
                ],
                'Why it failed' => [
                    'Status' => $failure['status'],
                    'Reason' => $failure['output'] ?: $failure['details'],
                ],
            ],
        ];
    }

    private function buildReport($failure)
    {
        return (int) $failure['bounce'] === 1
            ? $this->buildBounceReport($failure)
            : $this->buildSubmittedReport($failure);
    }

    /** Report for a bounce that Postal generated by itself. */
    private function buildBounceReport($failure)
    {
        $original = $this->fetchOne('SELECT * FROM messages WHERE id = ?', [$failure['bounce_for_id']]);
        $summary = [
            "Nobody sent this email from {$failure['mail_from']}. Postal created it automatically to tell "
            . "{$failure['rcpt_to']} that their message to {$failure['mail_from']} could not be delivered. "
            . "That notice has now failed as well (status: {$failure['status']}).",
        ];
        $sections = [];

        if ($original) {
            $headers = $this->loadHeaders($original);
            $isSpam = (int) $original['spam'] === 1;
            $summary[] = $isSpam
                ? 'The original email was marked as spam, so this is most likely safe to ignore.'
                : 'The original email was NOT marked as spam and did not reach its recipient. Check below whether it was wanted.';

            $reason = $this->fetchOne(
                "SELECT status, output, details FROM deliveries
                 WHERE message_id = ? AND status NOT IN ('Sent', 'SoftFail') ORDER BY id DESC LIMIT 1",
                [$original['id']]
            ) ?: [];

            $sections['1. Original email (received by your server)'] = [
                'From' => $this->header($headers, 'from') ?? $original['mail_from'],
                'Envelope sender' => $original['mail_from'],
                'Reply-To' => $this->header($headers, 'reply-to'),
                'To' => $original['rcpt_to'],
                'Subject' => $original['subject'],
                'Received' => $this->formatTime($original['timestamp']),
                'Received from' => $this->header($headers, 'received'),
                'Spam' => ($isSpam ? 'yes' : 'no') . ", score {$original['spam_score']}",
                'Postal message ID' => $original['id'],
            ];
            $sections['2. Why the original was not delivered'] = [
                'Status' => $reason['status'] ?? null,
                'Server response' => $reason['output'] ?? null,
                'Details' => $reason['details'] ?? null,
            ];
        } else {
            $summary[] = 'The original email is no longer in the Postal database.';
        }

        $sections['3. The bounce (created by Postal)'] = [
            'To' => $failure['rcpt_to'],
            'From' => $failure['mail_from'] . ' (filled in by Postal)',
            'Subject' => $failure['subject'],
            'Created' => $this->formatTime($failure['message_timestamp']),
            'Created by' => 'Postal itself, no credential was used',
            'Postal message ID' => $failure['message_id'],
        ];
        $sections['4. Why the bounce failed'] = $this->failureSection($failure);

        return [
            'subject' => "[Postal] Automatic bounce to {$failure['rcpt_to']} failed (not sent by you)",
            'title' => 'An automatic bounce could not be delivered',
            'summary' => $summary,
            'sections' => $sections,
        ];
    }

    /** Report for an email that somebody submitted to Postal. */
    private function buildSubmittedReport($failure)
    {
        $headers = $this->loadHeaders($failure);

        return [
            'subject' => "[Postal] Email from {$failure['mail_from']} to {$failure['rcpt_to']} failed ({$failure['status']})",
            'title' => 'An outgoing email was not delivered',
            'summary' => [
                "An email from {$failure['mail_from']} to {$failure['rcpt_to']} was not delivered (status: {$failure['status']}).",
            ],
            'sections' => [
                'Email' => [
                    'From' => $this->header($headers, 'from') ?? $failure['mail_from'],
                    'Envelope sender' => $failure['mail_from'],
                    'To' => $failure['rcpt_to'],
                    'Subject' => $failure['subject'],
                    'Postal message ID' => $failure['message_id'],
                ],
                'Who sent it and how' => [
                    'Credential' => $this->describeCredential($failure['credential_id']),
                    'Submitted' => $this->formatTime($failure['message_timestamp']),
                    'Mail program' => $this->header($headers, 'user-agent') ?? $this->header($headers, 'x-mailer'),
                    'Submission' => $this->header($headers, 'received'),
                    'Previous hop' => $this->header($headers, 'received', 1),
                ],
                'Why it failed' => $this->failureSection($failure),
            ],
        ];
    }

    private function failureSection($failure)
    {
        return [
            'Status' => $failure['status'],
            'Server response' => $failure['output'],
            'Error code' => $failure['code'],
            'Details' => $failure['details'],
            'Time' => $this->formatTime($failure['timestamp']),
            'Delivery ID' => $failure['id'],
        ];
    }

    private function describeCredential($credentialId)
    {
        if (empty($credentialId)) {
            return 'none recorded (not sent through an SMTP or API credential)';
        }

        // Credentials live in Postal's main database, not in the per-server one
        $mainDb = str_replace('`', '', $this->config['database']['main_name'] ?? 'postal');
        $credential = $this->fetchOne(
            "SELECT c.name, c.type, s.name AS server_name FROM `$mainDb`.credentials c
             LEFT JOIN `$mainDb`.servers s ON s.id = c.server_id WHERE c.id = ?",
            [$credentialId]
        );
        return $credential
            ? "{$credential['name']} ({$credential['type']}, mail server {$credential['server_name']})"
            : "#$credentialId (name not available)";
    }

    /** Parsed headers of a message: lowercase name => list of values. */
    private function loadHeaders($message)
    {
        // Raw messages are pruned by Postal after a while, so this may be empty
        $table = $message['raw_table'] ?? '';
        if (!preg_match('/^raw-\d{4}-\d{2}-\d{2}$/', $table)) {
            return [];
        }
        $row = $this->fetchOne("SELECT data FROM `$table` WHERE id = ?", [$message['raw_headers_id']]);

        $headers = [];
        foreach (preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]+/', ' ', $row['data'] ?? '')) as $line) {
            if (preg_match('/^([!-9;-~]+):\s*(.*)$/', $line, $match)) {
                $value = @iconv_mime_decode($match[2], ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
                $headers[strtolower($match[1])][] = $value === false ? $match[2] : $value;
            }
        }
        return $headers;
    }

    private function header($headers, $name, $index = 0)
    {
        return $headers[$name][$index] ?? null;
    }

    /** Extra details are optional: a failed lookup must not block the alert. */
    private function fetchOne($sql, $params)
    {
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetch() ?: null;
        } catch (PDOException $e) {
            $this->log('Could not load extra details: ' . $e->getMessage(), true);
            return null;
        }
    }

    private function formatTime($timestamp)
    {
        return date('Y-m-d H:i:s T', (int) $timestamp);
    }

    private function renderHtml($report)
    {
        // Subjects, headers and server responses come from strangers: always escape
        $escape = function ($value) {
            return nl2br(htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        };

        $html = '<h2>' . $escape($report['title']) . '</h2>';
        foreach ($report['summary'] as $paragraph) {
            $html .= '<p><strong>' . $escape($paragraph) . '</strong></p>';
        }
        if (isset($report['table'])) {
            $html .= $this->renderHtmlTable($report['table'], $escape);
            $report['sections'] = [];
        }
        foreach ($report['sections'] as $title => $rows) {
            $html .= "\n<h3>" . $escape($title) . "</h3>\n<ul>";
            foreach ($this->filledRows($rows) as $label => $value) {
                $html .= "\n<li><strong>" . $escape($label) . ':</strong> ' . $escape($value) . '</li>';
            }
            $html .= "\n</ul>";
        }
        return $html . "\n<p><em>This is an automated notification from your Postal monitoring system.</em></p>";
    }

    /** Styles are inline because mail clients often ignore style sheets. */
    private function renderHtmlTable($rows, $escape)
    {
        $style = 'border:1px solid #ccc;padding:6px 8px;text-align:left;vertical-align:top';
        $html = "\n<table style=\"border-collapse:collapse;font-size:13px\">\n<tr style=\"background:#f0f0f0\">";
        foreach (array_keys($rows[0]['cells']) as $column) {
            $html .= "<th style=\"$style\">" . $escape($column) . '</th>';
        }
        $html .= '</tr>';
        foreach ($rows as $row) {
            $html .= "\n<tr>";
            foreach ($row['cells'] as $column => $value) {
                $cell = $escape($value);
                if ($column === 'Subject' && $row['link'] !== null) {
                    $cell = '<a href="' . $escape($row['link']) . "\">$cell</a>";
                }
                $html .= "<td style=\"$style\">$cell</td>";
            }
            $html .= '</tr>';
        }
        return $html . "\n</table>";
    }

    private function renderText($report)
    {
        $text = $report['title'] . "\n\n" . implode("\n\n", $report['summary']) . "\n";
        foreach ($report['sections'] as $title => $rows) {
            $text .= "\n$title\n";
            foreach ($this->filledRows($rows) as $label => $value) {
                $text .= "  $label: " . str_replace("\n", "\n    ", $value) . "\n";
            }
        }
        return $text . "\nThis is an automated notification from your Postal monitoring system.\n";
    }

    private function filledRows($rows)
    {
        return array_filter(array_map(function ($value) {
            return trim((string) $value);
        }, $rows), 'strlen');
    }

    /** Send the weekly list of dropped spam once its scheduled time has passed. */
    public function sendSpamDigestIfDue()
    {
        $digestConfig = $this->config['spam_digest'] ?? [];
        if (!filter_var($digestConfig['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $day = $digestConfig['day'] ?? 'monday';
        $hour = (int) ($digestConfig['hour'] ?? 8);
        $due = strtotime("$day $hour:00");
        if ($due === false) {
            $this->log("Invalid spam_digest schedule: $day $hour:00", true);
            return;
        }
        $now = time();
        if ($due > $now) {
            $due = strtotime('-7 days', $due);
        }

        $stateFile = $digestConfig['state_file_path'] ?? dirname($this->stateFile) . '/last_spam_digest';
        $last = file_exists($stateFile) ? (int) trim(file_get_contents($stateFile)) : 0;
        if ($last >= $due) {
            return;
        }

        try {
            $report = $this->buildSpamDigest($last ?: strtotime('-7 days', $now), $now);
            if ($report === null) {
                $this->log('Spam digest: nothing was dropped, no email sent');
            } else {
                $this->sendReport($report, $this->config['notifications']['email']);
                $this->log('SUCCESS: Spam digest sent');
            }
            file_put_contents($stateFile, $now);
        } catch (Exception | PDOException $e) {
            // State is not saved, so the next check tries again
            $this->log('ERROR: Spam digest failed - ' . $e->getMessage(), true);
        }
    }

    /** Incoming mail that Postal dropped as spam in the given period, or null if there was none. */
    private function buildSpamDigest($from, $to)
    {
        // Postal has no separate status for this, only the text in "details"
        $stmt = $this->db->prepare("
            SELECT m.*
            FROM deliveries d
            JOIN messages m ON d.message_id = m.id
            WHERE d.timestamp > :from_time AND d.timestamp <= :to_time
            AND d.status = 'HardFail'
            AND m.scope = 'incoming'
            AND (d.details LIKE 'Message''s spam score is higher than the failure threshold%'
                OR d.details LIKE 'Message is spam and the route specifies it should be failed%')
            ORDER BY m.spam_score ASC, m.id ASC
        ");
        $stmt->execute(['from_time' => $from, 'to_time' => $to]);
        $messages = $stmt->fetchAll();
        if (!$messages) {
            return null;
        }

        $count = count($messages);
        $url = rtrim($this->config['spam_digest']['messages_url'] ?? '', '/');
        $sections = [];
        $table = [];
        foreach (array_slice($messages, 0, self::DIGEST_LIMIT) as $i => $message) {
            $subject = $this->defuse($message['subject']) ?: '(no subject)';
            $link = $url === '' ? null : "$url/{$message['id']}";
            $row = [
                'From' => $this->defuse($this->header($this->loadHeaders($message), 'from') ?? $message['mail_from']),
                'To' => $message['rcpt_to'],
                'Received' => $this->formatTime($message['timestamp']),
                'Score' => $message['spam_score'],
            ];
            $sections[($i + 1) . ". $subject"] = $row + ['Postal message' => $link ?? $message['id']];
            $table[] = ['link' => $link, 'cells' => ['ID' => $message['id'], 'Subject' => $subject] + $row];
        }

        $summary = [
            "Postal dropped $count incoming email(s) as spam between {$this->formatTime($from)} and {$this->formatTime($to)}. "
            . 'They were not delivered and the senders were not told.',
            'The lowest scores come first, because those are the most likely to be real mail.',
        ];
        if ($count > self::DIGEST_LIMIT) {
            $summary[] = 'Only the first ' . self::DIGEST_LIMIT . ' are listed here.';
        }

        return [
            'subject' => "[Postal] Weekly digest: $count email(s) dropped as spam",
            'title' => 'Emails dropped as spam',
            'summary' => $summary,
            'sections' => $sections, // plain text version
            'table' => $table,       // HTML version
        ];
    }

    /** Shorten text taken from spam and break its links, so the digest is not taken for spam itself. */
    private function defuse($text)
    {
        $text = trim((string) $text);
        if (iconv_strlen($text, 'UTF-8') > 100) {
            $text = iconv_substr($text, 0, 100, 'UTF-8') . '...';
        }
        return preg_replace('/(?<=[\p{L}\p{N}])\.(?=\p{L}{2})/u', '[.]', $text) ?? '(unreadable)';
    }

    /** Print the digest for the last given number of days without sending it. */
    public function previewSpamDigest($days)
    {
        $report = $this->buildSpamDigest(time() - $days * 86400, time());
        echo $report === null
            ? "Nothing was dropped as spam in the last $days day(s)\n"
            : "\nSubject: {$report['subject']}\n\n" . $this->renderText($report);
    }

    /** Print the notification for one delivery without sending it. */
    public function preview($deliveryId)
    {
        $failure = $this->fetchOne(self::FAILURE_COLUMNS . ' WHERE d.id = ?', [$deliveryId]);
        if (!$failure) {
            $this->log("Delivery $deliveryId not found", true);
            return false;
        }
        $mails = [[$this->config['notifications']['email'], $this->buildReport($failure)]];
        $sender = $this->senderToNotify($failure);
        if ($sender !== null) {
            $mails[] = [$sender, $this->buildSenderReport($failure)];
        }
        foreach ($mails as [$recipient, $report]) {
            echo "\n=== To: $recipient\nSubject: {$report['subject']}\n\n" . $this->renderText($report);
        }
        return true;
    }

    public function startContinuousMonitoring()
    {
        $interval = $this->config['monitoring']['check_interval_minutes'] ?? 5;
        $this->log("Starting continuous monitoring (check every $interval minutes)");
        $this->log("Press Ctrl+C to stop monitoring");

        while (true) {
            $this->checkForFailedDeliveries();
            $this->sendSpamDigestIfDue();
            sleep($interval * 60);
        }
    }
}

// CLI handling
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}

// Check command line arguments
$options = getopt('c:', ['once', 'test', 'help', 'config:', 'preview:', 'preview-digest::']);

if (isset($options['help'])) {
    echo "Usage: php postal_monitor.php [options]\n";
    echo "Options:\n";
    echo "  --once              Run a single check and exit\n";
    echo "  --test              Send a test email and exit (for SMTP testing)\n";
    echo "  --preview=ID        Print the notification for a delivery ID without sending it\n";
    echo "  --preview-digest[=DAYS]  Print the spam digest for the last DAYS days (default 7) without sending it\n";
    echo "  --config=FILE       Use specific config file\n";
    echo "  -c FILE             Use specific config file (short form)\n";
    echo "  --help              Show this help message\n";
    echo "\n";
    echo "Without options, runs in continuous monitoring mode.\n";
    exit(0);
}

$configFile = $options['config'] ?? $options['c'] ?? null;
$monitor = new PostalMonitor($configFile);

if (isset($options['test'])) {
    // Test mode - send test email and exit
    $success = $monitor->sendTestEmail();
    exit($success ? 0 : 1);
} elseif (isset($options['preview'])) {
    exit($monitor->preview((int) $options['preview']) ? 0 : 1);
} elseif (isset($options['preview-digest'])) {
    $monitor->previewSpamDigest(((int) $options['preview-digest']) ?: 7);
} elseif (isset($options['once'])) {
    $monitor->checkForFailedDeliveries();
    $monitor->sendSpamDigestIfDue();
} else {
    // Check if test_mode is enabled in config file
    $testingConfig = $monitor->config['testing'] ?? [];
    if (filter_var($testingConfig['test_mode'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        $success = $monitor->sendTestEmail();
        exit($success ? 0 : 1);
    }
    
    $monitor->startContinuousMonitoring();
}
