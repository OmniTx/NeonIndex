# SimpleFiles

A small PHP file manager that works on most hosting. One PHP file, no
database, no Composer, no CDN, no build step.

Built from scratch as a simpler, safer successor to NeonIndex. The analysis
behind the rewrite is in [ANALYSIS.md](ANALYSIS.md).

## Requirements

- PHP 7.4 or newer (8.x recommended)
- A writable folder for the app, so it can create `files/` and `data/`
- Optional: ZipArchive extension for folder ZIP download and ZIP extraction.
  Everything else works without it.

Works on Apache, LiteSpeed, nginx + PHP-FPM, and IIS. No rewrite rules needed.

## Install

1. Upload `index.php`, `favicon.svg`, `.htaccess`, `web.config`, `files/`, and `data/` to a
   folder on your hosting.
2. Open that folder in a browser.
3. First run asks you to create the admin password. There is no default
   password. The hash is stored in `data/config.php`.
4. Put files in `files/`, or upload them from the admin UI.

That is the whole install. To update, replace `index.php`; your `files/` and
`data/` stay untouched.

## Features

- Browse folders, breadcrumbs, sort by name/size/date, recursive search
- Public read-only mode (optional, off by default) with admin login for writes
- Chunked uploads (2 MB chunks) for large files on shared hosting, with a
  no-JavaScript upload fallback
- Downloads with HTTP Range support (resumable) and HEAD
- Folder ZIP and selected-items ZIP download, with temp files that clean up
  even when a download is interrupted
- Safe ZIP extraction (zip-slip and symlink entries are refused)
- Create folder/file, rename, delete, bulk delete, bulk move
- Text file editor (up to 1 MB), image/audio/video/PDF preview
- Modern SaaS theme in the style of current product dashboards: neutral
  surfaces, one indigo accent, rounded cards, sticky blurred top bar,
  list/grid views, drag-and-drop upload, modal dialogs, toast messages,
  storage meter, light/dark toggle, responsive, no external assets
- Settings page: title, public mode, upload limit, password change

## Security model

- Password stored only as a `password_hash` in `data/config.php`, a PHP file
  that prints nothing if requested directly. `data/` also ships deny rules
  for Apache and IIS.
- Login rate limiting (5 failures locks that IP for 15 minutes), session ID
  regeneration, HttpOnly + SameSite=Lax cookie, Secure on HTTPS.
- CSRF token on every POST, including chunked uploads.
- Path traversal, absolute paths, NUL bytes, and symlink escapes are refused;
  containment is checked on the real path with a directory boundary.
- Server-executable extensions (`.php`, `.phtml`, `.cgi`, `.htaccess`, ...)
  cannot be uploaded, created, renamed to, or extracted unless you explicitly
  allow them in Settings. `files/` ships rules denying script execution.
- HTML/SVG/XML are never served inline as active content; text and code
  preview as `text/plain`.
- Chunked uploads are bound to the admin session, stored under `data/`
  (never the public tree), size- and completeness-checked, and never
  overwrite an existing file unless you tick Overwrite.

## Configuration

Settings live in the admin Settings page. For advanced setups, edit
`data/config.php` directly; it is a PHP file returning an array:

```php
<?php
return array(
    'title' => 'SimpleFiles',
    'password_hash' => '$2y$10$...',
    'public_browse' => false,
    'max_upload_mb' => 512,       // 0 = server limit only
    'allow_executable' => false,
    'root_path' => '',            // '' = ./files, or a relative/absolute path
);
```

`root_path` can point at an existing folder, for example a downloads
directory elsewhere in your account. Keep it outside the app folder if your
host allows, and never point it at a folder containing other applications.

## nginx note

The shipped `.htaccess` rules are ignored by nginx. `data/config.php` is safe
to request directly (it returns an array and prints nothing), but for defense
in depth add:

```nginx
location ^~ /data/ { deny all; }
location ^~ /files/ {
    location ~ \.(php|phtml|phar|cgi|pl|asp|aspx|jsp|shtml)$ { deny all; }
}
```

Adjust the paths if SimpleFiles lives in a subfolder.

## Forgot the password?

Delete the `password_hash` line's value in `data/config.php` (set it to `''`)
via your host's file manager, then reload. First-run setup appears again.
Anyone with filesystem access can do this, which is the correct trust level
for shared hosting.

PDF preview uses bundled [PDF.js](https://mozilla.github.io/pdf.js/) (Apache License 2.0, see `assets/PDFJS-LICENSE`), so PDFs render even when the browser is set to download them.

## License

MIT. See [LICENSE](LICENSE).
