# Postal Error Reporting System

A PHP CLI tool for monitoring Postal mail server delivery failures and sending email notifications.

## Features

- Monitors MariaDB database for failed deliveries
- Filters for outgoing messages only
- Notifies both the admin and the original sender about delivery failures
- Tells automatic bounces apart from mail that somebody really sent, and shows the original email behind a bounce
- Shows which credential was used to send the failed email
- Sends an optional weekly digest of incoming mail dropped as spam
- Prevents notification loops by excluding monitor-generated emails
- Tracks already processed failures to avoid duplicate notifications
- Sends detailed email notifications about delivery failures
- Supports both continuous monitoring and single-check modes
- Configurable via INI configuration files
- Systemd service integration with journal logging
- Professional Debian package for easy deployment

## Quick Start

### Option 1: Debian Package (Recommended)

1. **Download the latest .deb package from GitHub Releases**
2. **Install the package:**
   ```bash
   sudo dpkg -i postal-monitor_*.deb
   ```
3. **Configure:**
   ```bash
   sudo vi /etc/postal-monitor/config.ini
   sudo systemctl start postal-monitor
   ```

## Configuration

The system uses INI configuration files with the following sections:

### Database Configuration
```ini
[database]
host = localhost
port = 3306
user = postal
password = your_db_password
name = postal-server-1
; Postal's main database, used to look up credential names (default: postal)
main_name = postal
```

### SMTP Configuration
```ini
[smtp]
host = localhost
port = 587
user = your_smtp_user
password = your_smtp_password
use_tls = true
```

### Notification Settings
```ini
[notifications]
email = admin@yourdomain.com
from_email = postal-monitor@yourdomain.com
; Also send failure notification to the original sender (mail_from)
notify_sender = true
; Only notify senders in these domains, comma separated (default: domain of from_email)
sender_domains = yourdomain.com
```

- `notify_sender` - when `true` (default), the original sender of the failed email gets a separate, shorter email with the recipient, subject and reason. The credential, mail program and mail hops are only in the admin's email. Set to `false` to only notify the admin. Failed bounces always go to the admin only, because Postal created them and the "sender" did not send anything.
- `sender_domains` - only senders in these domains are notified. Postal does not verify the envelope sender, so this stops notifications from going to outside addresses. Without this setting, only the domain of `from_email` is allowed.

### Monitoring Settings
```ini
[monitoring]
check_interval_minutes = 5
state_file_path = /var/lib/postal-monitor/last_checked_delivery_id
```

### Weekly Spam Digest
```ini
[spam_digest]
; Weekly email listing incoming mail that Postal dropped as spam
enabled = true
day = monday
; Hour in PHP's time zone (often UTC)
hour = 8
; Optional: Postal web UI address of the message list, used for links
; messages_url = https://postal.yourdomain.com/org/ORG/servers/SERVER/messages
```

Postal drops incoming mail above the server's spam failure threshold (or on routes with spam mode "Fail") without telling anyone. The digest lists those emails, lowest score first, so you can spot a real one and open it in Postal. It is off unless `enabled = true` is set, and nothing is sent when nothing was dropped. If the monitor was not running at the scheduled time, the digest is sent on the next check. The first digest covers the last 7 days.

## Usage

### Manual Execution

```bash
# Run a single check
php postal_monitor.php --config=/etc/postal-monitor/config.ini --once

# Start continuous monitoring
php postal_monitor.php --config=/etc/postal-monitor/config.ini

# Print the notification for a delivery ID without sending it
php postal_monitor.php --config=/etc/postal-monitor/config.ini --preview=12345

# Print the spam digest for the last 30 days without sending it
php postal_monitor.php --config=/etc/postal-monitor/config.ini --preview-digest=30

# Show help
php postal_monitor.php --help
```

### Systemd Service (Recommended)

```bash
# Start the service
sudo systemctl start postal-monitor

# Enable automatic startup
sudo systemctl enable postal-monitor

# Check status
sudo systemctl status postal-monitor

# View logs
sudo journalctl -u postal-monitor -f
```

### Development/Testing

```bash
# Single check with local config
php postal_monitor.php --config=config.local.ini --once

# Continuous monitoring with local config
php postal_monitor.php --config=config.local.ini
```

## How It Works

1. **Database Monitoring:** The script queries the `deliveries` table for entries with status not equal to 'Sent' or 'SoftFail'
2. **Message Filtering:** It joins with the `messages` table to ensure only outgoing messages are considered
3. **State Tracking:** Uses a state file to track the last checked delivery ID to avoid duplicate notifications
4. **Email Notification:** Sends detailed HTML email notifications with failure information

## SQL Query Used

```sql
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
JOIN messages m ON d.message_id = m.id
WHERE d.id > :last_checked_id
AND d.status NOT IN ('Sent', 'SoftFail')
AND m.scope = 'outgoing'
AND m.mail_from != :monitor_from_email
ORDER BY d.id ASC
```

The `mail_from != :monitor_from_email` filter prevents notification loops — if a notification email itself fails to deliver, it won't trigger another notification.

## Notification Email Content

For an email that somebody sent through Postal (admin's version):
- Sender, recipient and subject
- Who sent it and how: credential name, mail program and mail hops (as far as the headers show them)
- Why it failed: status, server response and details

For a bounce that Postal created itself:
- A clear note that nobody sent it
- The original email that caused it, including its spam score, and why that email was not delivered
- The bounce and why it failed

## Troubleshooting

1. **Database Connection Issues:**
   - Verify database credentials in config.ini
   - Ensure MariaDB is running and accessible
   - Check firewall settings

2. **Email Notification Issues:**
   - Verify SMTP settings in config.ini
   - Test SMTP connectivity manually
   - Check mail server logs

3. **Service Issues:**
   - Check service status: `sudo systemctl status postal-monitor`
   - View logs: `sudo journalctl -u postal-monitor --since "1 hour ago"`
   - Test configuration: `sudo -u postal-monitor postal-monitor --once`

4. **Permission Issues:**
   - Ensure postal-monitor user has access to state directory
   - Check file permissions: `ls -la /var/lib/postal-monitor/`

## Security Considerations

- Configuration files have restricted permissions (640, root:postal-monitor)
- Service runs with dedicated user account and minimal privileges
- No new privileges, private tmp, protected system directories
- Use encrypted SMTP connections (TLS/SSL)
- Consider using application-specific database user with read-only access

## Building from Source

```bash
# Install build dependencies
sudo apt update
sudo apt install dpkg-dev php-cli php-mysql composer

# Build the package
./build_deb.sh

# Install the built package
sudo dpkg -i postal-monitor_*.deb
```

## Dependencies

- PHP 7.4 or higher
- PDO MySQL extension
- Composer for dependency management
- PHPMailer for email sending
