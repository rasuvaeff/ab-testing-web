# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.2.0 — 2026-12-31

- **Breaking:** needs `rasuvaeff/ab-testing` 0.2, where a targeting rule gets the subject id.
  With its `share` rule two experiments never have one subject id; a guest who signs in
  gets the slot of the user, also when `transferOnSignIn` handed a variant over.

## 0.1.0 — 2026-12-30

- First version: the middleware, the signed subject and assignment cookies, consent,
  sign-in, targeting context, signed receipts.
