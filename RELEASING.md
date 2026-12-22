# Releasing

Client sites install releases by themselves. Publishing one is the moment it reaches them.

1. Set the version in `altly.php` (header and `ALTLY_VERSION`), `readme.txt` (Stable tag) and `package.json`, and date the section in `CHANGELOG.md`.
2. Merge to `main` with green checks.
3. Push a tag: `git tag v1.2.0 && git push origin v1.2.0`. The workflow checks that the versions agree, builds `altly.zip`, and creates a **draft** release with the zip and its SHA-256.
4. Download the draft's zip, install it on a test site, and check it.
5. Publish the draft. Sites see it within 12 hours.

**If a release is bad:** publish a fixed, higher version. Sites do not go back by themselves. Deleting the release only stops sites that have not updated yet.

**What a site trusts:** the encrypted connection to GitHub, and whoever may publish in this repository. There is no separate signature. So keep write access small, require two-factor sign-in, and protect `main` and `v*` tags. A tag runs the workflow of the commit it points to: commits from before 1.2.0 still publish at once instead of making a draft, which is why tags need protection.
