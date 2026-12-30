# Protected Media References

Date: 2026-12-29

Status: Draft. Proposes an amendment to [ADR 4](004-use-dedicated-slot.md).

## Context

A Subject page and a MediaWiki File page can have different readers. Revision slots are readable with their pages, so
placing a file title and version in the Subject's slot can disclose them to a reader who cannot read the file. Placing
the original Subject's identity on the File page can disclose it to a reader who cannot read the Subject.

## Decision

A media Value on a Subject page contains opaque reference IDs. Separate protected MediaWiki metadata pages hold the
authoritative mapping from each reference ID to a managed-file ID, selected version and fingerprint. A separate
protected managed-file record, keyed by that opaque ID, holds the opaque File title and storage identity: schema,
original Subject ID, media ID and original filename. Neither the ID nor the File title encodes the original Subject.
The Subject revision remains authoritative for which references it contains. The IDs are not credentials.

Each reference selects a specific version. Changing that selection creates a new reference; the previous mapping remains
available to historical revisions. Managed files and their metadata are retained when references or the original
Subject are removed. The Subject wiki retains the bytes. A derived local lookup index may map opaque File titles to
storage paths, but it is rebuildable from the protected managed-file records and is not authoritative.

This is an exception to ADR 4's decision not to create dedicated pages for structured data.

## Consequences

* Subject page readers can see opaque IDs and the number of media references, but the mapping is separately protected.
* Backups and transfers need the metadata pages and referenced file versions as well as Subject revisions. A
  Subject-only export cannot reconstruct the mapping.
* File titles and metadata must not expose the original Subject to unauthorized readers. Protecting metadata pages and
  their read, enumeration and transfer surfaces requires validation before this decision can be accepted.
* Historical references depend on retaining their mappings and selected file versions.

## Related

* [ADR 27: Access Control](027-access-control.md)
