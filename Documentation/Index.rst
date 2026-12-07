..  _start:

============
TCA API Sync
============

:Extension key:
   tca_api_sync

:Package name:
   maikschneider/tca-api-sync

:Version:
   |release|

:Language:
   en

:Author:
   Maik Schneider & Contributors

:License:
   This document is published under the
   `Open Publication License <https://www.opencontent.org/openpub/>`__.

:Rendered:
   |today|

----

TCA API Sync copies a page tree and its records from one TYPO3 instance into
others. The source exposes the records with
`EXT:tca_api <https://extensions.typo3.org/extension/tca_api>`__, the targets
import them with
`EXT:external_import <https://extensions.typo3.org/extension/external_import>`__.

----

..  card-grid::
    :columns: 1
    :columns-md: 2
    :gap: 4
    :class: pb-4
    :card-height: 100

    ..  card:: :ref:`Introduction <introduction>`

        What is synchronised and how.

    ..  card:: :ref:`Source <source>`

        Expose a page tree with an API key.

    ..  card:: :ref:`Target <target>`

        Configure, run and schedule the import.

    ..  card:: :ref:`Deletion <deletion>`

        What is deleted, the deletion limit and local records.

    ..  card:: :ref:`Known problems <known-problems>`

        Current limitations.

..  Table of Contents

..  toctree::
    :maxdepth: 2
    :titlesonly:
    :hidden:

    Introduction/Index
    Source/Index
    Target/Index
    Deletion/Index
    KnownProblems/Index
