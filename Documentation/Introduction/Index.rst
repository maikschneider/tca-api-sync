..  _introduction:

============
Introduction
============

A page tree is maintained once in a source instance, for example a manual,
and appears read-only in any number of target instances. Editors of a target
can add their own pages and records next to the synchronised ones.

..  _introduction-how:

How it works
============

*   The source exposes one TCA API list resource per table. Every record
    carries a ``_sync`` block with the raw values a target needs: uid, pid,
    sorting, language, translation parent and the number of file references.
*   The target runs one external_import configuration per table. The records
    land below the root page of one site, the *anchor*. The source root page
    itself is not imported; its records move to the anchor.
*   Each copied record stores its origin ``<sourceId>:<table>:<uid>`` in the
    column ``tx_tcaapisync_origin``. It is the key for updates and deletions,
    and it marks the record as synchronised.
*   Files are downloaded as originals into a local folder and reused by their
    SHA1. Links (``t3://page``, ``t3://record``, ``t3://file``) are rewritten
    to the local records, a content anchor (``#c<uid>``) to the local content
    element. A link loses an anchor whose content element has no local copy
    yet, such as a page link to content synchronised after the pages; the
    next run of that table restores it.
*   Synchronised records are locked in the target backend. Only a running
    synchronisation may change them.

..  _introduction-requirements:

Requirements
============

=============================  ======================
Package                        Version
=============================  ======================
PHP                            ``^8.2``
TYPO3                          ``^13.4 || ^14.3``
maikschneider/tca-api          ``^2.4`` (source)
maikschneider/api-key          ``^1.1`` (source)
cobweb/external_import         ``^9.1`` (target)
cobweb/svconnector_json        ``^6.0`` (target)
=============================  ======================

Install the extension on both sides:

..  code-block:: bash

    composer require maikschneider/tca-api-sync
