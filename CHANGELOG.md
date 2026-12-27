# Changelog

## Unreleased (v3 rewrite branch)

- Rebuilt from scratch as SimpleFiles: one PHP file, PHP 7.4+, no database,
  no Composer, no CDN assets.
- Modern SaaS theme: neutral surfaces, indigo accent, rounded cards,
  sticky blurred top bar, list/grid views, drag-and-drop upload zone,
  modal rename/delete, toast notifications, storage meter.
- First-run setup with hashed admin password (8+ characters), login rate
  limiting, optional public read-only browsing.
- Chunked uploads bound to the admin session, stored outside the public
  tree, with completeness and overwrite checks.
- Range downloads, safe ZIP download/extraction, executable-upload blocking.
- cPanel Git Version Control deployment via `.cpanel.yml`.

## NeonIndex 2.3.6

- Last release of the previous directory lister. See ANALYSIS.md for the
  review that led to the rewrite.
