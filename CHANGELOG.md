# Changelog

All notable changes to this project are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this
project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- Bulk discard and the Reply drafts screen no longer stop with a
  `TypeError`. Core fires `admin_post_{action}` and the menu page hook with
  no arguments and passes the callback an empty string, which the typed
  `?array` parameters refused. Both hooks now point at handlers that take no
  parameters (#10).
- The provider base URL is refused when its host is, or resolves to, a
  loopback, private, link-local, shared or reserved address, at save and
  again before every call, so the server never sends the provider key to
  an internal service by mistake. A new setting, "Allow a local provider"
  (off by default), allows a self-hosted provider on such an address.
  While a stored URL is refused, generation is off with an admin notice
  and drafts stay queued (#25).

## [0.1.0] - 2026-11-18

### Added

- Intake on `comment_post` with every rule of the PRD: comment type, spam
  and trash, staff, own replies, post state, closed comments, length in
  Unicode characters, links, contact details, blocked words across scripts,
  author history, kill switch, rate limits, daily cap, no letters, and a
  veto-only filter. Every skip is recorded on the comment.
- Generation in WP-Cron, WP-CLI or gen-queue, with claims, re-checks,
  a generic prompt with marked data blocks, schema and reply validation,
  one retry, backoff, a provider hold, and a writing-system flag.
- Reply drafts screen, inline panel on the Comments screen, publish, edit
  and publish, approve and publish, regenerate with a note, draft anyway,
  discard and bulk discard.
- Cookie-only publish route; no automatic, bulk or CLI publish path.
- Daily call cap with an atomic counter in the site timezone, kill switch
  option and constant, per-thread, per-post and per-author limits.
- Optional integrations with gen-queue, spend-meter and prompt-library.
- `wp comment-draft-replies` with status, list, show, run, backfill,
  discard, kill, cap, hold and purge.
- Housekeeping, retention, privacy exporter and eraser, privacy policy
  text, Site Health test, multisite support, uninstall.
- Example HTTP API caller, must-use loader and filter examples.

[Unreleased]: https://github.com/IndianOpinion/comment-draft-replies/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/IndianOpinion/comment-draft-replies/releases/tag/v0.1.0
