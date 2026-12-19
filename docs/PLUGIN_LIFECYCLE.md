# Plugin lifecycle policy

Every plugin `update-info.json` declares one lifecycle:

| Lifecycle | Meaning | Production rollout |
| --- | --- | --- |
| `active` | Supported production component | Eligible |
| `compatibility` | Compatibility layer for older integrations | Install only when that integration is still required |
| `example` | Reference/demo implementation | Do not install |
| `deprecated` | Superseded component retained for migration | Do not install on new sites |

All currently shipped plugins use the `active` lifecycle. Removed compatibility,
example, and deprecated components must not be reintroduced into the production
baseline without a documented migration requirement.

The shared updater renders lifecycle notices on WordPress plugin and update admin
screens. The release validator rejects missing or unknown lifecycle values.
