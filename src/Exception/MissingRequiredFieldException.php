<?php

declare(strict_types=1);

namespace YcSdk\Exception;

// $message is taken by \Exception, hence messageName/fieldName.
final class MissingRequiredFieldException extends YcException
{
    public function __construct(public readonly string $messageName, public readonly string $fieldName)
    {
        parent::__construct(sprintf('Missing required field "%s" in %s', $fieldName, $messageName));
    }
}
