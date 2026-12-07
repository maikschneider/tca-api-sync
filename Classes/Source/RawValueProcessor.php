<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Source;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\ColumnProcessorInterface;

/**
 * Serves the stored value. TCA API turns link fields into URLs of the source
 * site, a target needs the typolink to point it at its own records.
 */
final class RawValueProcessor implements ColumnProcessorInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function process(mixed $value, ColumnDefinition $config, array $context): mixed
    {
        return $value;
    }
}
