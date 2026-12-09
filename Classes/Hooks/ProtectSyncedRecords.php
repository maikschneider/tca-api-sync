<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Hooks;

use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Target\OriginColumn;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;

/**
 * Synchronised records belong to the source: outside a synchronisation
 * DataHandler neither changes, moves nor deletes them, and no record gets an
 * origin. Local records, also on synchronised pages, stay editable.
 *
 * Deleting a local page still deletes synchronised pages below it: DataHandler
 * deletes subpages without command hooks. The next synchronisation restores them.
 */
final class ProtectSyncedRecords
{
    private const LOCKED_COMMANDS = ['move', 'delete'];

    /**
     * @param array<string, mixed>|null $incomingFieldArray
     */
    public function processDatamap_preProcessFieldArray(?array &$incomingFieldArray, string $table, int|string $id, DataHandler $dataHandler): void
    {
        if (SyncContext::isActive() || !OriginColumn::isDefinedFor($table) || $incomingFieldArray === null) {
            return;
        }
        unset($incomingFieldArray[OriginColumn::NAME]);
        $origin = $this->origin($table, $id);
        if ($origin !== '') {
            $incomingFieldArray = null;
            $this->reject($table, (int)$id, $origin);
        }
    }

    public function processCmdmap(string $command, string $table, int|string $id, mixed $value, bool &$commandIsProcessed, DataHandler $dataHandler): void
    {
        if (SyncContext::isActive() || !\in_array($command, self::LOCKED_COMMANDS, true) || !OriginColumn::isDefinedFor($table)) {
            return;
        }
        $origin = $this->origin($table, $id);
        if ($origin !== '') {
            $commandIsProcessed = true;
            $this->reject($table, (int)$id, $origin);
        }
    }

    private function origin(string $table, int|string $id): string
    {
        if (!MathUtility::canBeInterpretedAsInteger($id)) {
            return '';
        }

        return (string)(BackendUtility::getRecord($table, (int)$id, OriginColumn::NAME, '', false)[OriginColumn::NAME] ?? '');
    }

    private function reject(string $table, int $uid, string $origin): void
    {
        $languageService = $GLOBALS['LANG'] ?? null;
        $sourceId = strstr($origin, ':', true) ?: $origin;
        $label = $languageService instanceof LanguageService
            ? $languageService->sL('LLL:EXT:tca_api_sync/Resources/Private/Language/locallang.xlf:synced.locked')
            : '%s %d is synchronised from "%s" and can only be changed in the source.';
        GeneralUtility::makeInstance(FlashMessageService::class)
            ->getMessageQueueByIdentifier()
            ->enqueue(new FlashMessage(sprintf($label, $table, $uid, $sourceId), '', ContextualFeedbackSeverity::WARNING, true));
    }
}
