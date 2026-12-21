<div align="center">

<h1>Storvanta</h1>

<img src="site/public/logo.svg" width="360">

</div>

**Verified recovery, not a smaller backup.**

**Storvanta** is the product; **Stratum** is its code name — what you'll see in the repo slug, env vars (STRATUM_TAG), and container/image names.

[![License: Apache-2.0](https://img.shields.io/badge/License-Apache--2.0-blue.svg)](https://www.apache.org/licenses/LICENSE-2.0)
[![Docs](https://img.shields.io/badge/storvanta.app-blue)](https://storvanta.app)
[![CI](https://github.com/storvanta/stratum/actions/workflows/ci.yml/badge.svg)](https://github.com/storvanta/stratum/actions/workflows/ci.yml)

## What is Storvanta

Storvanta is a storage-aware backup and recovery platform built around one idea: classify storage before you back it up, and verify you can restore it before you need to.

It connects to your servers over SSH (never as root), discovers every Docker volume and bind mount, classifies each path as persistent, regeneratable, derived, or not-backable — with a confidence tier and a reason for every decision — then builds a backup plan that excludes disposable data (caches, transcode outputs, `node_modules`) so restic never sees it. Every restore is tested into a fresh location alongside the original, and the result is expressed as a Recovery Score (0–100) for every restore.

## The five-second version

| | |
|---|---|
| **What it classifies** | Docker volumes, bind mounts, tmpfs mounts; every path gets `data_nature` (PERSISTENT / REGENERATABLE / DERIVED / NOT_BACKABLE / UNRESOLVED) plus a `tier` (EXPLICIT / CONFIDENT / LIKELY / UNKNOWN) — two separate fields that never collapse into one ([classification model](https://storvanta.app/concepts/data-nature-vs-tier)) |
| **What it backs up** | Whatever survives classification: PERSISTENT data is REQUIRED; DERIVED/NOT_BACKABLE is EXCLUDED; UNKNOWN blocks the plan until you decide ([policy matrix](https://storvanta.app/concepts/policy-matrix)) |
| **Where backups go** | Any S3-compatible destination: S3, B2, R2, Wasabi, MinIO, Hetzner, RustFS — whatever restic already speaks ([backup model](https://storvanta.app/reference/config-and-env)) |
| **How it runs** | SSH-only in v1 — one `ServerExecutor` abstraction, no agent, no live Proxmox API ([execution seam](https://storvanta.app/architecture/server-executor)) |
| **How recovery is proved** | Restores land in a fresh location next to the original, never in-place; a weekly/on-demand verified restore produces the Recovery Score ([Recovery Score](https://storvanta.app/trust/recovery-score)) |
| **What it is not** | Not a PaaS, not a restic GUI, not a Proxmox competitor, not a managed control plane ([roadmap](https://github.com/storvanta/stratum/tree/main/docs/roadmap.md)) |

<p align="center">
  <img src="site/public/demo/product-story.svg" alt="Discover mounts, classify with verdict chips and tiers, plan with excluded bytes, verified restore counting to Recovery Score 100" width="100%">
</p>

## Key features

| Area | Highlights |
|---|---|
| Classify | Every path gets `data_nature` and a separate `tier`; two fields that never collapse ([classification model](https://storvanta.app/concepts/data-nature-vs-tier)) |
| Plan | Policy computed from nature and tier; UNKNOWN paths block finalization by design ([policy matrix](https://storvanta.app/concepts/policy-matrix)) |
| Back up | Any S3-compatible destination: restic speaks S3, B2, R2, Wasabi, MinIO, Hetzner; disposable data never reaches restic ([backup model](https://storvanta.app/reference/config-and-env)) |
| Verify | Restores land in a fresh location alongside the original, never in-place; every restore scored 0–100 ([Recovery Score](https://storvanta.app/trust/recovery-score)) |
| Operate | Schedules, drift alerts that self-heal, shareable reports stamped with the running version ([alerts](https://storvanta.app/using/alerts)) |

## Screenshots

| Surface | |
|---|---|
| Classifications review | <img src="site/public/screenshots/classifications-light.png" alt="Classifications review — light theme" width="400"> <img src="site/public/screenshots/classifications-dark.png" alt="Classifications review — dark theme" width="400"> |
| Plan finalization | <img src="site/public/screenshots/plan-light.png" alt="Plan finalization — light theme" width="400"> <img src="site/public/screenshots/plan-dark.png" alt="Plan finalization — dark theme" width="400"> |
| Dashboard | <img src="site/public/screenshots/dashboard-light.png" alt="Dashboard — light theme" width="400"> <img src="site/public/screenshots/dashboard-dark.png" alt="Dashboard — dark theme" width="400"> |
| Recovery Score | <img src="site/public/screenshots/recovery-score-light.png" alt="Recovery Score — light theme" width="400"> <img src="site/public/screenshots/recovery-score-dark.png" alt="Recovery Score — dark theme" width="400"> |

## Quick start

```bash
git clone https://github.com/storvanta/stratum.git
cd stratum
docker compose up -d
```

Full walkthrough: https://storvanta.app/start/quick-start

## Releases

SemVer tags (e.g. `v0.1.0`) on `main` are the release registry. The Actions docker workflow builds images tagged `vX.Y.Z`, `stable`, `latest`, and a short SHA; deploys pin `STRATUM_TAG`. Images bake their version (release tag or short SHA) and the sidebar displays it.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Security

Private vulnerability reporting — see [SECURITY.md](SECURITY.md).

## License

Apache-2.0 — see [LICENSE](LICENSE).