# Security Policy

## Supported versions

| Version line                              | What it gets             |
| ----------------------------------------- | ------------------------ |
| The newest stable line                    | All fixes                |
| Older lines with the same first number    | Security fixes only      |
| The last line of the first number before  | Security fixes only      |
| Everything older                          | Nothing, please upgrade  |

A line is the first two numbers of a version: 1.2.3 is in line 1.2. The
[latest release](https://github.com/mindstellar/shopclass/releases/latest) shows the newest stable
line. Beta and rc versions get fixes until they become stable. Always use the newest release of
your line.

**Example.** Say the latest release is 3.2.5, and the last 2.x line was 2.8:

| You run       | You get                                    |
| ------------- | ------------------------------------------ |
| 3.2.x         | All fixes                                  |
| 3.1.x, 3.0.x  | Security fixes only                        |
| 2.8.x         | Security fixes only                        |
| 2.7 and older | Nothing, upgrade to 2.8 or, better, to 3.2 |

## Reporting a vulnerability

**Report privately.** Use
[GitHub's private vulnerability reporting](https://github.com/mindstellar/shopclass/security/advisories/new),
or email navjottomer@gmail.com if you cannot.

Do not open a public issue or pull request for a security bug. Shopclass is self-hosted, so a
public report exposes every install that has not yet upgraded.

Include what you can:

- What the vulnerability is, and the impact
- Steps to reproduce
- Affected version
- Any suggested fix

## What to expect

- Acknowledgement within 72 hours
- An assessment and a target fix version within 7 days
- Credit in the advisory and the changelog, unless you prefer otherwise

Please give us time to ship a fix and let sites upgrade before publishing details. We will
agree a disclosure date with you rather than impose one.

## Scope

In scope: the Shopclass core in this repository.

Out of scope:

- Bundled plugins and themes — report those on their own repositories
- Third-party plugins and themes we do not publish
- Issues that require a server already misconfigured by its owner (world-writable files,
  exposed `config.php`, a database open to the internet)
- Missing hardening headers with no demonstrated impact

## No bug bounty

There is no paid bounty. Reports are credited in the advisory.
