# ThemisDB Build Fulfillment

Owns the pipeline from an active Order Request license to a GitHub Actions build and a protected WordPress download.

## Current foundation

- A successful `themisdb_license_activated` hook creates at most one build job per license.
- Jobs retain only minimized order/license identifiers and entitlement fields; raw license material is never placed in workflow inputs or public build metadata.
- Raw build access tokens are short-lived in WordPress transients; only HMAC hashes remain in the job table.
- Direct GitHub ticket/PR synchronization remains owned by ThemisDB GitHub Bridge.
- Public GitHub release listings remain owned by the Downloads plugins.

The dispatch, signed callback and protected artifact route are implemented next on top of this persisted job contract.
