# Changelog

## Unreleased

- Generation install hashes each staged path once and reuses that name for the later link.
- Migration history reads each migration file once and checks the digest of those bytes.
- Generation install reuses directory listings while checking paths, before it writes.
- Panel and migration planning reuses directory listings and scans each Composer classmap once.
- Schema compilation and migration history hash each panel id once.
- An outbox append encodes the envelope once, including the conflict check.
- `AudienceGate::publish()` now denies an allow whose admission or content verdict is already expired.
- Register the social module extension point, typed SocKit settings and problem definitions with Packman.
- Expose Laravel service providers for the reactions, posts and groups modules.
