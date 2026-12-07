<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Step;

use Cobweb\ExternalImport\Step\AbstractStep;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * A synchronisation must run as admin, like the CLI and the scheduler do:
 * DataHandler silently drops excluded fields for other users, so their runs
 * would store incomplete records.
 */
#[Autoconfigure(public: true, shared: false)]
final class RequireAdminStep extends AbstractStep
{
    public function run(): void
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if ($user instanceof BackendUserAuthentication && $user->isAdmin()) {
            return;
        }
        $this->importer->addMessage('Only administrators can run a synchronisation.');
        $this->abortFlag = true;
    }
}
