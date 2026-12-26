# Knowledge Base customization

These files define the Knowledge Base's sidebar, directories, Schemas and seed Subjects, separate from
the NeoWiki demo data. The seed contains Estonia, Germany, Russia, USA, John Doe, Acme Ltd and an
Employment Link between John and Acme. Subject and Relation IDs are fixed so the Relations resolve
after installation. Acme uses `organization-001` for both its External ID and registration number.
Subject seed files are grouped by kind in subfolders under `Subject/`. The importer
also reads other immediate Subject subfolders and files directly under `Subject/`. Each Subject's
`mainSubject` ID determines its wiki page title.

Organizations can have optional Facts, edited and stored with the Organization. Each Fact requires
a begin date and details and may have an end date and multiple web links. Facts appear in individual
frames, newest begin date first, and their details support multiple lines. Partial dates sort by their
earliest possible day; Facts with missing or invalid dates appear last. This display is configured in
`Docker/LocalSettings.local.php`.
It also requires a NeoWiki image built from this checkout; `make knowledge-base` pulls a prebuilt image
and does not build the frontend changes.

Person Addresses are displayed one per line. This is configured in `Docker/LocalSettings.local.php`;
other multi-part text properties retain their comma-separated display.

When creating an Organization, its Label follows its Legal name until the Label is edited, and the
form opens on Legal name. A new Person's Label similarly follows the Last name, First name and optional
Middle name, in that order; the form opens on Last name. Later changes to those properties do not
change the stored Label.

For a new Person whose Countries include the seeded Russia Subject, External ID follows
`ru-inn-` plus Tax number. For a new Organization whose Country is Russia, it follows
`ru-inn-` plus Registration number. The default stays empty until the number is supplied,
and stops following it if External ID is edited. Existing Subjects are unchanged.

Person pages show Employers and Organization pages show an alphabetical Employees list, using incoming
`EmploymentLink` Relations. Each Employment Link has a separate details link. Use **Add employer** or
**Add employee** to create a link; its dates, position, percentage and details can be edited on its page.
The list includes employments regardless of dates; people without a last name appear under `#`.
Up to 50 referencing Subjects are checked, so results may be incomplete. The sections are not shown on
historical revisions.

Person and Organization pages show Ownerships from incoming `OwnershipLink` Relations, with links to
the other party and the Ownership Link. Organization pages separate Owners from owned Organizations.
Use **Add owned Organization** or **Add owner** to search for a party and create an Ownership Link.
Add owners one at a time; the link's details page allows its percentage, dates and details to be edited.
An owner may be a Person or an Organization. Up to 50 referencing Subjects are checked, so the section
may be incomplete; it is not shown on historical revisions.

Person and Organization pages also show Managements from incoming `ManagementLink` Relations. A Person
page lists managed Organizations; an Organization page lists its Managers. Use **Add managed Organization**
or **Add manager** to create a Management Link, then edit its dates and details on the link's page. The
same lookup limit and historical-revision restriction apply.

Person pages show Family Relationships from incoming `FamilyRelationship` Relations, linking to the other
Person and displaying the relationship type and any dates and details. Use **Create family relationship**
to find another Person, choose the relationship type and enter optional dates and details. For newly created
Parent-Child relationships, choose the parent: the parent is saved as `Person 1` and the child as `Person 2`.
Older relationships may not follow that convention. Up to 50 referencing Subjects are checked, so results
may be incomplete; the section is not shown on historical revisions. Existing wikis need the FamilyRelationship
Schema imported separately; `make import-knowledge-base` updates only the site JavaScript and other interface pages.

The Person and Organization Schemas no longer define `Employments`, `Ownerships` or `Managements`. Updating an
existing wiki's Schemas does not delete old Statements; the sections use the Relations on the link Subjects instead.
Update those Schema pages separately on existing wikis: `make import-knowledge-base` updates the site
JavaScript but not Schemas.

Run `make knowledge-base` to start the Docker stack and seed an uninitialized wiki. The first run on
an existing demo wiki replaces the Main Page and matching Schemas and seed Subjects, and deletes
pages in the bundled demo set that were originally created by the NeoWiki demo importer, including
later edits to those pages.
Other pages are retained. The demo's EDM Mapping is retained because the Docker stack configures
its projection.

Subsequent runs preserve the seeded data, but replace `MediaWiki:Sidebar`, `Organizations`, `Persons`
and `MediaWiki:Common.js`. Review those pages before running the command. If the demo importer is run
again, use `make seed-knowledge-base` to replace the demo content and reapply the seed; this also
replaces changes to the matching Schemas, seed Subjects and Main Page. Run `make import-knowledge-base`
to reapply only the sidebar, directory pages and site JavaScript to a running wiki.
The menu import briefly restarts MediaWiki to refresh its interface cache.

`make down` stops and removes the containers but preserves the wiki and its customization in Docker
volumes. `make remove` also deletes those volumes and their data.

Run `node --test tests/knowledge-base/*.test.cjs` to check the seed and directory behavior. The optional
integration tests modify and delete pages: run them only against an isolated test wiki, setting
`KNOWLEDGE_BASE_TEST_WIKI` to its `/w` URL and `KNOWLEDGE_BASE_TEST_CONTAINER` to its container name.
