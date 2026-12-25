# Text Pattern Constraint

Date: 2026-12-25

Status: Accepted. Amends [ADR 26](026-validation-severity-levels.md).

## Context

Text properties cannot constrain the characters or format of their values. In particular, a Schema cannot require a
phone number to contain digits only.

## Decision

Add an authorable `pattern` Constraint to `text` properties. Each non-empty value part is checked against the regular
expression; authors can anchor it to require a whole-part match. A mismatch is reported as `pattern-mismatch`, with
the offending part index and the severity configured for `pattern`.

`pattern` accepts a regular-expression string and supports the same object form for severity as other scalar
Constraints. Its default severity is `warning`. `pattern-mismatch` is an authorable violation backed by `pattern`,
extending ADR 26's severity model.

## Consequences

* Schema authors can constrain text formats without adding a Property Type.
* The Schema JSON format gains a `pattern` field on `text` properties.
* The JSON Schema returned for a text property's value includes the configured pattern.
