..  _deletion:

========
Deletion
========

A record that is no longer in the source list is deleted in the target. This
includes records that were hidden, moved out of the tree or deleted in the
source. Records without an origin are never deleted by a synchronisation.

..  _deletion-limit:

Deletion limit
==============

Before external_import deletes, the run is checked against a limit:
deletions may not exceed the larger of ``deletion.minimum`` records and
``deletion.ratio`` percent of the synchronised records of the table. Above
the limit the run stops without deleting anything.

Inserts and updates of that run are already stored at this point, the
deletions are held back. The finishing step does not run either: source
sorting, parent fields, links to records of the same run and page moves wait
for the next run that passes.

..  confval:: deletion.minimum
    :type: int
    :default: 5

    Deletions that are always allowed.

..  confval:: deletion.ratio
    :type: int
    :default: 20

    Share of the synchronised records in percent.

..  confval:: deletion.allowMass
    :type: bool
    :default: false

    Switches the limit off. Enable it for the one run after a large part of
    the source was removed on purpose, then disable it again.

..  _deletion-local:

Local records below deleted pages
=================================

Deleting a page deletes everything on and below it. Before a synchronised
page is deleted, local pages and records of any table on it or below it move
to a collection page directly below the anchor. Inline children of other
tables, file references for example, stay with their parent; local inline
children of a synchronised table move like other local records. Local
translations of synchronised records are deleted with their original, as
TYPO3 does on every delete. A deleted page translation deletes the records in
its language on the default language page; local records among them move to
the collection page as well, and so does an inline child in that language
whose parent is in another language. The page is created when needed, has no
origin and its title is set with:

..  confval:: orphanPageTitle
    :type: string
    :default: Orphaned local content

The run report lists every moved record.
