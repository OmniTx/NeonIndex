# NeonIndex analysis (OmniTx/NeonIndex, main @ 1c44d93)

Reviewed 2026-12-27: 22 files, about 4,500 lines. `index.php` (807 lines) and
`admin.php` (925 lines) hold most logic plus all HTML; `src/` has
UploadService, UpdateService, MarkdownParser, ConfigManager, CommentService,
RateLimiter, FileSystem. Public UI depends on Bootstrap, Bootstrap Icons, and
Google Fonts from CDNs.

## What is good and worth keeping

- Public directory listing with optional admin login, which matches the
  files.ajkerproducts.com use case.
- Chunked uploads and streamed downloads, right ideas for shared hosting.
- CSRF tokens on POST actions, `hash_equals` in the public login, realpath
  checks before file operations, hidden-file list.
- Theme toggle, README display, bulk delete/move, in-browser text editing.

## Problems found

### Security

1. **Default plaintext password.** If `.env` is missing, admin password
   defaults to a known value. The password is stored plaintext in `.env`
   inside the docroot and is rendered back into the admin settings form as a
   text input. No login rate limiting; admin login does not regenerate the
   session ID (public login does).
2. **Chunked upload path traversal and overwrite.** `mergeChunks()` builds
   the final path from the client-supplied filename, including subdirectories,
   with no `..` validation, no size enforcement, and silent overwrite. Missing
   chunks are skipped, producing corrupt files reported as success. Chunk temp
   files live in a predictable `.upload_temp` folder inside the public tree.
3. **Sibling-prefix path escape.** `sanitizePath()` checks
   `str_starts_with($realPath, BASE_DIR)` without a trailing separator, so a
   sibling like `uploads-evil` passes the prefix test for `uploads`.
4. **Executable uploads.** Nothing blocks uploading `.php` into the web-served
   `uploads/` tree; on many shared hosts that file then executes.
5. **Inline view XSS.** `action=view` serves files inline with a sniffed MIME
   type, so uploaded HTML/SVG can run script in the site origin.
6. **Dead but dangerous updater.** `UpdateService` is not wired to any page,
   but if enabled it downloads a zipball, `extractTo()` with no zip-slip or
   signature checks, copies over the app, and backs up the whole root
   (including `.env` and uploads) into a web-accessible `backups/` folder.
   Its curl download does not verify HTTP status.
7. **Config injection.** Settings save writes raw `KEY=value` lines; a newline
   in any field injects arbitrary config keys, including the admin password.
8. **Unauthenticated `?clear_cache=1`** resets OPcache for anyone.
9. Session cookie flags (HttpOnly, SameSite, Secure) are never set; sessions
   may be stored in a web-accessible `sessions/` folder.
10. Comments and download logs are JSON/log files in the docroot, protected
    only by the hidden-file list, not by server rules.

### Portability and correctness

- Requires PHP 8.0+ (`str_starts_with`, `match`, `mixed`) and ZipArchive for
  headline features; UI breaks offline or where CDNs are blocked.
- README claims resumable downloads, but the download handler ignores the
  `Range` header entirely. No HEAD support either.
- Folder ZIP orphaned temp files in the system temp dir (fixed 2026-12-27 in
  `downloadFolderAsZip()`, commit 1c44d93).
- Duplicated logic between `index.php` and `admin.php` (auth, sanitize,
  rename, delete, upload) that has already drifted, e.g. session regeneration
  and password comparison differ between the two logins.
- Feature bloat for a file lister: comments, Markdown parser, auto-updater,
  download logging, each adding attack surface and maintenance.
- `.gitignore` is a generic Python/Node template; no tests, no CI except a
  release workflow.

## Design decisions for the rewrite (SimpleFiles)

Keep the proven core, drop the rest:

- **One PHP file**, no Composer, no database, no CDN, no build step.
  PHP 7.4+; ZipArchive and fileinfo are optional enhancements, detected at
  runtime, never required to boot.
- **First-run setup** creates a `password_hash` in `data/config.php`
  (a PHP file returning an array, so direct web access executes to blank
  output even on nginx). No default password, ever.
- Managed files live in `files/` by default, outside the app code, with
  shipped `.htaccess`/`web.config` rules denying script execution there.
  Server-executable extensions are blocked on upload/create/rename by default.
- Public read-only browsing is an explicit opt-in setting; writes always need
  admin session plus CSRF. Login is rate-limited, session cookie is
  HttpOnly/SameSite=Lax/Secure-on-HTTPS, ID regenerated on login.
- Path handling rejects `..`, absolute paths, and NUL bytes before touching
  the filesystem, then verifies realpath containment with a trailing
  separator. Symlinks escaping the root are never followed.
- Chunked uploads keep the large-file win but store chunks in `data/`
  (not the public tree), bind them to the admin session, validate filename,
  sizes, and chunk completeness, merge by streaming, and never overwrite
  silently.
- Downloads support single-range requests and HEAD. Preview serves only safe
  types inline; HTML/SVG/XML download as attachments. Markdown is shown as
  text, not rendered, removing the parser and its XSS surface.
- Folder/selected ZIP uses the fixed temp-file lifecycle: stale sweep,
  `ignore_user_abort`, shutdown cleanup. ZIP extraction validates every
  entry against zip-slip and skips symlink entries.
- Dropped: comments, auto-updater, download logs, settings-in-`.env`.
  Updates are "replace index.php", which is the honest shared-hosting model.
