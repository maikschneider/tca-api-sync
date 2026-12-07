<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Form;

use MaikSchneider\TcaApiSync\Target\OriginColumn;
use TYPO3\CMS\Backend\Form\FormDataProviderInterface;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Shows the edit form of a synchronised record read-only and says where it
 * comes from. DataHandler would discard the changes anyway.
 */
final class SyncedRecordReadOnly implements FormDataProviderInterface
{
    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public function addData(array $result): array
    {
        $origin = (string)($result['databaseRow'][OriginColumn::NAME] ?? '');
        if ($result['command'] !== 'edit' || $origin === '' || !OriginColumn::isDefinedFor((string)$result['tableName'])) {
            return $result;
        }

        foreach (array_keys($result['processedTca']['columns'] ?? []) as $column) {
            $result['processedTca']['columns'][$column]['config']['readOnly'] = true;
        }

        $languageService = $GLOBALS['LANG'] ?? null;
        if ($languageService instanceof LanguageService && !($result['isInlineChild'] ?? false)) {
            $label = 'LLL:EXT:tca_api_sync/Resources/Private/Language/locallang.xlf:';
            GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()->enqueue(new FlashMessage(
                $languageService->sL($label . 'synced.form'),
                sprintf($languageService->sL($label . 'synced.title'), strstr($origin, ':', true) ?: $origin),
                ContextualFeedbackSeverity::INFO,
            ));
        }

        return $result;
    }
}
