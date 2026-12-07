..  _known-problems:

==============
Known problems
==============

*   Deleting a local page in the target also deletes synchronised pages below
    it. DataHandler deletes subpages without asking the command hooks. The
    next synchronisation creates them again.
*   Deletions only happen through a full list. There is no incremental mode.
*   A target site holds the tree of one source root per source id.
*   The JSON connector's own ``hydra`` paginator drops the query parameters
    from the second page on, see
    ``AbstractPaginator::mergePagingParameter()`` in svconnector_json. The
    extension ships its own paginator; do not switch it back.
*   Workspaces are not supported. Synchronised records are written live.
