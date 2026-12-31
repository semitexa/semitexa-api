# Changelog

Changes to `semitexa/api` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.31.0130 — 2026-12-31

### Changed
- A machine credential says who it is to the rule about the apps of a site: one bound to no site is the owner of the install, one bound to a site is that site, and a personal access token stays its account. Until now a route that belongs to an app took every service credential for a guest, so it was refused where the app is restricted, and one bound to no site also where the app is off or is for the owner of the install alone. `POST /mcp` already had it so. **Check** the service credentials that must not reach such an app, and those bound to no site first: give them other scopes, or none for that route.

## 2026.12.30.0435 — 2026-12-30

### Security
- A personal access token or a connected application could go on after a password reset, when the message that ends them was lost. The package that keeps the accounts can now refuse whatever was allowed before a given moment and end it at its next use. `semitexa/os` does this for its accounts. **Check** an `AccountAccessInterface` of your own: to have this it must implement `TokenAccountAccessInterface`.
- The port of an OAuth redirect address has to be a number from 1 to 65535, or be left out. An address with other characters after the port could pass for a registered one on the person's own computer, and the authorization code was sent there. **Check** an application that registered such an address: it is refused now and has to register again.
- Refresh tokens, authorization codes and the secrets of machine credentials are hidden in the trace of an error. A database that failed while a token was renewed was enough to put one in a log that keeps the arguments of calls.

### Changed
- A connected application counts from the moment the person said yes, not from the exchange of the code up to a minute later. The time kept for the connection is that moment.
