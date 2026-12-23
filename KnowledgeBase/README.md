# Knowledge Base customization

These files are the Knowledge Base's sidebar and alphabetical Subject directories, separate from the
NeoWiki demo data. They expect the wiki to have `Organization` and `Person` Schemas.

Run `make knowledge-base` to start the Docker stack, initialize the demo wiki if needed, and install
the customization. On an existing wiki it preserves the database, but replaces the complete contents
of `MediaWiki:Sidebar`, `Organizations`, `Persons`, and
`MediaWiki:Common.js`; review existing content before running it. It does not import or modify Schemas
or other pages. A fresh wiki has the demo Schemas, not the customized Knowledge Base Schemas.

Run `make import-knowledge-base` to reapply just these four pages to an initialized, running wiki.
The demo importer replaces `MediaWiki:Sidebar`, so reapply the customization after importing demo data.

`make down` stops and removes the containers but preserves the wiki and its customization in Docker
volumes. `make remove` also deletes those volumes and their data.

Run `node --test tests/knowledge-base/alphabetical-subjects.test.cjs` to check the directory behavior
and import targets.
