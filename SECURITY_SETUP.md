# MT Project security setup

The application now uses environment-based database credentials, hardened sessions, same-origin checks for POST requests, login throttling, forced replacement of short passwords, and upload/configuration protections. These controls reduce common risks; they cannot protect a server from someone who has administrator or hosting-panel access.

## Before putting the site on the internet

1. Serve the site only over HTTPS. Apache must be configured to redirect HTTP to HTTPS. The secure session cookie setting detects HTTPS directly and supports a trusted reverse proxy that sets `X-Forwarded-Proto`.
2. Create a dedicated MySQL account for this application, scoped only to `db_project_mt`. Do not use MySQL `root` on a public server. The schema bootstrap runs migrations, so the account needs the DDL rights required by the current migrations. Never grant global privileges or access to other databases.
3. Set `MT_DB_HOST`, `MT_DB_NAME`, `MT_DB_USER`, and `MT_DB_PASS` in the Apache service/vhost environment, then restart Apache. Do not put production credentials in PHP source, Git, or a web-accessible file. The `root` with blank password fallback in `config/database.php` is for local XAMPP development only.
4. Keep `display_errors` off and `log_errors` on in production PHP. Keep server logs outside the public web directory and restrict access to them.
5. Keep backups encrypted and outside the website directory. Make a database backup before deployments and periodically confirm that a backup can be restored.
6. Give each developer a separate account with only the access needed for their task. Revoke their database, hosting, and repository access when the work ends. A person with server administrator or unrestricted database access can still alter or copy the site and its data.

## Apache notes

The `.htaccess` files disable directory listings, deny direct access to configuration and database dump files, and prevent common script extensions from running in upload folders. Apache must allow `.htaccess` overrides (`AllowOverride`) and have `mod_headers` enabled for those rules to apply. Verify the rules on the actual host after deployment; a host that ignores `.htaccess` needs equivalent virtual-host rules.

The application will create its login-attempt table and add a session-version column when it next connects to MySQL. Existing sessions may be asked to sign in again. Accounts with passwords shorter than 12 characters must replace them after signing in.

The current local `C:\xampp\php\php.ini` also has `display_errors=On`, `display_startup_errors=On`, `expose_php=On`, and an `extension=imagick` entry although the Imagick DLL is missing. The project suppresses normal application error display and removes the `X-Powered-By` response header. For production, set `display_errors=Off`, `display_startup_errors=Off`, and `expose_php=Off` in the active PHP configuration, and remove or install the unused Imagick extension entry so its startup warning does not appear. Restart Apache after PHP configuration changes.
