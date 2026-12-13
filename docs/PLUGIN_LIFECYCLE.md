# Plugin lifecycle policy

Every plugin `update-info.json` declares one lifecycle:

| Lifecycle | Meaning | Production rollout |
| --- | --- | --- |
| `active` | Supported production component | Eligible |
| `compatibility` | Compatibility layer for older integrations | Install only when that integration is still required |
| `example` | Reference/demo implementation | Do not install |
| `deprecated` | Superseded component retained for migration | Do not install on new sites |

Current classifications:

| Plugin | Lifecycle | Replacement |
| --- | --- | --- |
| `themisdb-graph-navigation` | `deprecated` | `themisdb-graph-navigation-v2` |
| `themisdb-horizon` | `compatibility` | Pulse integrations and the feature-specific plugins |
| `wordpress-integration-example` | `example` | A production-specific ThemisDB integration package |

The shared updater renders lifecycle notices on WordPress plugin and update admin screens. The release validator rejects missing or unknown lifecycle values; compatibility, example, and deprecated packages remain releasable for existing installations, but must not be part of a fresh production baseline.
