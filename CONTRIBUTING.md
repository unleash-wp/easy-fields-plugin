# Contributing to Easy Fields

Thank you for helping. Bug reports, ideas and pull requests are all welcome.

## What happens with your pull request

We develop Easy Fields in another place and update this repository with each release. So we do not merge pull requests
here. We review your change, take it over as a commit in your name, and it comes back with the next version. We name
you in the changelog, and we close your pull request with a note once the version is out. A change may be altered
during review, or not taken; either way we tell you why.

## Report a bug or ask for a feature

Open an [issue](../../issues/new/choose). A small `block.php` that shows the problem helps the most.
Security problems go the way described in [SECURITY](SECURITY.md).

## Change the code

You need Node 22 and, to run WordPress locally, Docker.

```bash
npm ci
npm run build   # editor scripts from src/ and library/src/
npm run lint
npm run env start   # WordPress with this plugin
```

- Change the sources, not `build/` or `library/build/`. We build those ourselves.
- PHP follows the WordPress coding standards: escape on output, check capabilities, prefix globals.
- Keys, option names, hooks and message IDs are in English.
- Keep a pull request to one thing, and say how you tested it.
- We cannot take changes to `package.json`, the lock file or the build configuration from a pull request. If you
  need one, describe it in an issue.

By sending a change you agree to publish it under GPL-2.0-or-later.
