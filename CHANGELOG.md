# Changelog

## NeonIndex 3.0.0

- Rebuilt from scratch as NeonIndex: one PHP file, PHP 7.4+, no database,
  no Composer, no CDN assets.
- Modern SaaS theme: neutral surfaces, indigo accent, rounded cards,
  sticky blurred top bar, list/grid views, drag-and-drop upload zone,
  modal rename/delete, toast notifications, command palette (Ctrl+K),
  preview modal fitted to window, bundled PDF.js viewer.
- First-run setup with hashed admin password (8+ characters), login rate
  limiting, optional public read-only browsing.
- Chunked uploads bound to the admin session, stored outside the public
  tree, with completeness and overwrite checks.
- Range downloads, safe ZIP download/extraction, executable-upload blocking.
- README.md rendering on the listing like the original, including
  profile layout tables, badges, and centered blocks.
- cPanel Git Version Control deployment via `.cpanel.yml`.

## NeonIndex 2.3.6

- Last release of the previous directory lister. See ANALYSIS.md for the
  review that led to the rewrite.
