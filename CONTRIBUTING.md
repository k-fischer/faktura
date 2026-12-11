# Contributing

## Branches

| Branch | Purpose |
| --- | --- |
| `develop` | Default branch. All work is merged here first. |
| `main` | Released code only. Every commit on `main` is a release (or a hotfix). |
| `feature/…`, `fix/…`, `chore/…` | Short-lived branches, created from `develop`. |

Both `main` and `develop` are protected: no force pushes, no deletion, changes
only through pull requests, and the test jobs (`php`, `integration`,
`frontend`) must pass before merging.

## Day-to-day work

1. Branch from `develop`: `git switch -c feature/my-change origin/develop`.
2. Open a pull request against `develop`.
3. Add a line to `CHANGELOG.md` under `## [Unreleased]`
   ([Keep a Changelog](https://keepachangelog.com/en/1.1.0/) sections:
   Added, Changed, Fixed, Removed, Security).
4. Merge with **Squash and merge** once CI is green.

## Releases

A release moves `develop` into `main`:

1. On a branch from `develop` (e.g. `release/x.y.z`), set the version in
   `appinfo/info.xml` and move the CHANGELOG entries from "Unreleased" to a
   section `## [x.y.z] - YYYY-MM-DD`. Merge it into `develop` (squash).
2. Open a pull request from `develop` to `main` titled `Release x.y.z`.
3. Merge it with **Create a merge commit** (not squash), so that `develop`
   stays an ancestor of `main` and the next release has no conflicts.
4. Tag the merge commit on `main` and push the tag:
   `git fetch origin main && git tag vx.y.z origin/main && git push origin vx.y.z`.
5. The workflow `.github/workflows/release.yml` builds
   `faktura-x.y.z.tar.gz`, installs it into fresh Nextcloud 35 and 34,
   updates from the previous release and publishes the GitHub release
   (0.x versions as pre-release).
6. Then `.github/workflows/appstore.yml` signs the release for the Nextcloud
   App Store (`appinfo/signature.json` via `occ integrity:sign-app`, plus a
   SHA-512 signature of the tarball), replaces the tarball in the GitHub
   release with the signed one and publishes it in the App Store. It needs
   the repository secrets `APP_PRIVATE_KEY`, `APP_CERTIFICATE` and
   `APPSTORE_TOKEN`. To (re)publish an existing tag by hand: Actions →
   App Store → Run workflow.

Versions follow [Semantic Versioning](https://semver.org/).

## Hotfixes

An urgent fix for a released version can branch from `main` (`fix/…`) and be
merged into `main` with its own version bump and tag, as above. Afterwards
merge `main` back into `develop` (pull request `main` → `develop`, merge
commit) so the fix is not lost.
