# Staff Mail

A lightweight, self-hosted webmail application for small offices and teams running on shared hosting (cPanel). Built with PHP 8.0+ and designed for internal office communication without external dependencies.

![PHP Version](https://img.shields.io/badge/PHP-8.0%2B-blue)
![License](https://img.shields.io/badge/license-MIT-green)
![Status](https://img.shields.io/badge/status-production--ready-brightgreen)

## ✨ Features

- **Full Webmail Interface**: Read, compose, send, and manage emails
- **Reply & Reply All**: Separate buttons for precise recipient control
- **Auto-Save Drafts**: Messages save automatically every 10 seconds (demo mode)
- **Email Signatures**: Support for text and image signatures
- **File Attachments**: Upload and download files (up to 10MB, 5 files)
- **Folder Management**: Inbox, Starred, Sent, Drafts, Trash
- **Search Functionality**: Search messages by content, sender, or subject
- **Staff Directory**: Admin panel for managing team members
- **Responsive Design**: Works on desktop and mobile devices
- **Demo Mode**: Test without mail server setup

## 🚀 Quick Start

### Requirements

- **PHP 8.0+** (8.1-8.3 recommended)
- **PDO MySQL** or **PDO SQLite** extension
- **OpenSSL** extension
- **mbstring** extension
- Web server (Apache with mod_rewrite, or nginx)

### Installation (cPanel Shared Hosting)

1. **Create a subdomain** (recommended): `mail.yourdomain.com`

2. **Upload files** via cPanel File Manager or FTP

3. **Create MySQL database** in cPanel:
   ```
   Database name: cpuser_staffmail
   Database user: cpuser_mailapp
   Password: [generate strong password]
   ```

4. **Configure** - Edit `config.php`:
   ```php
   'admin_email' => 'admin@yourdomain.com',
   'demo_mode' => false,
   'db_driver' => 'mysql',
   'mysql' => [
       'host' => '127.0.0.1',
       'name' => 'cpuser_staffmail',
       'user' => 'cpuser_mailapp',
       'pass' => 'your-db-password',
   ],
   'imap_host' => 'localhost',
   'smtp_host' => 'localhost',
   ```

5. **Set permissions** - Make `data` folder writable (chmod 755)

6. **Visit your site** - Database tables create automatically

7. **Sign in** with your existing email account credentials

### Local Development Setup

1. Clone the repository:
   ```bash
   git clone https://github.com/wallsandgates/Staff-Mail.git
   cd Staff-Mail
   ```

2. Copy sample config:
   ```bash
   cp config.sample.php config.php
   ```

3. Edit `config.php` for local testing:
   ```php
   'demo_mode' => true,
   'db_driver' => 'sqlite',
   ```

4. Start PHP server:
   ```bash
   php -S localhost:8000
   ```

5. Visit `http://localhost:8000`

6. Login with:
   - Email: `admin@office.local`
   - Password: `password`

## 📖 Documentation

- **[Installation Guide](INSTALL.txt)** - Detailed setup instructions
- **[Security Best Practices](docs/SECURITY.md)** - Hardening recommendations
- **[Production Deployment](docs/PRODUCTION.md)** - Go-live checklist
- **[API Documentation](docs/API.md)** - Technical reference

## 🔒 Security Features

- ✅ **SQL Injection Protection** - Parameterized queries throughout
- ✅ **XSS Prevention** - All output HTML-escaped
- ✅ **CSRF Protection** - Token validation on all forms
- ✅ **Password Security** - Bcrypt hashing
- ✅ **File Upload Security** - Type validation, size limits, extension blocking
- ✅ **Session Security** - HttpOnly, SameSite, secure cookies
- ✅ **Path Traversal Protection** - Sanitized file paths
- ✅ **Protected Directories** - .htaccess blocks sensitive files

### Known Limitations

- No rate limiting (add before public deployment)
- No two-factor authentication
- No virus scanning on uploads
- Audit logging minimal

See [Production Readiness Report](docs/PRODUCTION-READINESS.md) for detailed security audit.

## 🛠️ Configuration Options

### Essential Settings

| Setting | Description | Default |
|---------|-------------|---------|
| `demo_mode` | Test mode (no mail server needed) | `false` |
| `db_driver` | Database: `mysql` or `sqlite` | `mysql` |
| `imap_host` | Incoming mail server | `localhost` |
| `smtp_host` | Outgoing mail server | `localhost` |
| `admin_email` | First admin account (must exist) | - |

### SMTP Configuration

```php
'smtp_enabled' => true,
'smtp_host' => 'mail.yourdomain.com',
'smtp_port' => 465,              // 465 for SSL, 587 for TLS
'smtp_secure' => 'ssl',          // 'ssl' or 'tls'
'smtp_auth' => true,
'smtp_user' => '',               // Leave empty to use signed-in user
'smtp_pass' => '',
```

### Attachment Limits

```php
'attachment_max_files' => 5,
'attachment_max_mb' => 10,
'signature_max_bytes' => 2 * 1024 * 1024,  // 2MB
```

## 🏗️ Architecture

```
staffmail/
├── includes/           # Core PHP modules
│   ├── auth.php       # Authentication & authorization
│   ├── db.php         # Database layer
│   ├── mailbox.php    # Email operations
│   ├── wire.php       # IMAP/SMTP clients
│   ├── attachments.php # File handling
│   └── signature.php  # Signature management
├── assets/            # CSS and images
├── data/              # User uploads & database
│   ├── attachments/   # Email attachments
│   └── signatures/    # User signature images
├── login.php          # Login page
├── mail.php           # Main mail interface
├── admin.php          # Staff management
└── config.php         # Configuration
```

## 🤝 Contributing

Contributions welcome! Please:

1. Fork the repository
2. Create a feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

### Development Guidelines

- Follow PSR-12 coding standards
- Use strict types (`declare(strict_types=1);`)
- Add type hints and return types
- Write descriptive commit messages
- Test on PHP 8.0, 8.1, 8.2, 8.3

## 📝 Changelog

### Version 2.0.0 (Current)

**New Features:**
- ✨ Reply vs Reply All buttons
- ✨ Auto-save drafts (every 10 seconds)
- ✨ Signature images display in messages
- ✨ Gmail-style reply formatting with visual separators

**Improvements:**
- 🔒 Enhanced security headers
- 🐛 Fixed signature image rendering
- 📱 Better mobile responsiveness
- ⚡ Performance optimizations

### Version 1.0.0

- Initial release
- Core webmail functionality
- IMAP/SMTP support
- Demo mode for testing

## 🧪 Testing

### Smoke Test Checklist

Before deploying to production:

- [ ] Can sign in with real mailbox credentials
- [ ] Inbox loads and displays messages
- [ ] Can compose and send email
- [ ] Can receive external emails
- [ ] Attachments upload and download
- [ ] Signature displays correctly
- [ ] Reply and Reply All work
- [ ] Admin panel accessible
- [ ] HTTPS enabled with valid certificate
- [ ] /config.php returns 403 Forbidden

### Production Testing

```bash
# Test SMTP connectivity
php test-smtp.php

# Check database connection
php setup-db.php --check
```

## 📊 Browser Support

- ✅ Chrome 90+
- ✅ Firefox 88+
- ✅ Safari 14+
- ✅ Edge 90+
- ⚠️ IE 11 (not supported)

## 🌍 Deployment

### Recommended Hosting

- **cPanel Shared Hosting** - Primary target
- **VPS with cPanel** - Better performance
- **Managed WordPress Hosting** - Most compatible

### Not Recommended

- Serverless platforms (requires persistent IMAP connections)
- Free hosting (resource limits)

## 💰 Production Readiness

**Security Audit Grade: B- (73/100)**

**Suitable for:**
- ✅ Internal office use (VPN-protected)
- ✅ Small teams (< 50 users)
- ⚠️ Public internet (with hardening)

**Not suitable for:**
- ❌ High-security environments
- ❌ Large enterprises (100+ users)
- ❌ Compliance-critical applications (HIPAA, PCI-DSS)

See [Production Readiness Report](docs/PRODUCTION-READINESS.md) for details.

## 🆘 Troubleshooting

### "Could not connect to MySQL"
→ Change `mysql.host` to `'127.0.0.1'`

### Sign-in fails with correct password
→ Change `imap_host` to `'mail.yourdomain.com'`

### Emails won't send
→ Change `smtp_host` to `'mail.yourdomain.com'` or try port 587 with TLS

### Attachments won't upload
→ Set data folder to chmod 775, check PHP upload_max_filesize

### Blank page or 500 error
→ Check PHP version is 8.0+, view error_log in cPanel

## 📜 License

MIT License - see [LICENSE](LICENSE) file for details

## 👥 Credits

**Developed by:** Walls and Gates  
**Contributors:** @Underlord

Built with ❤️ for small office teams

## 🔗 Links

- **Demo:** [https://demo.staffmail.example.com](https://demo.staffmail.example.com)
- **Documentation:** [https://docs.staffmail.example.com](https://docs.staffmail.example.com)
- **Support:** [GitHub Issues](https://github.com/wallsandgates/Staff-Mail/issues)

---

**Note:** This software is provided "as is" without warranty. Always back up your data and test thoroughly before production deployment.
