ITI Letters - setup (XAMPP)
1. Copy this folder to C:\xampp\htdocs\iti-letters  (replace old files if upgrading)
2. Start Apache + MySQL. phpMyAdmin -> Import -> schema.sql  (skip if iti_letters already exists)
3. Edit config.php: DB password (if any), reference prefix, signature lines
4. Open http://localhost/iti-letters/
   - First visit: "First-time setup" page -> create the admin username + password.
   - After that, everyone logs in at http://localhost/iti-letters/login.php
5. Admin -> Users: add staff accounts.
   Staff: print letters, add/edit recipients.  Admin: also templates, users, delete.

Security built in: login (hashed passwords), lock after 5 wrong attempts (15 min),
auto logout after 30 min idle, CSRF protection, SQL-injection safe queries,
HTML escaping, .htaccess blocks config/sql files, print history shows who printed.

Print dialog: A4, Margins None, Headers/footers OFF, Background graphics ON.
