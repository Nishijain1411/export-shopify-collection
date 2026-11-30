<?php

namespace App\Exceptions;

use Exception;

class ShopifyBulkOperationException extends Exception
{
    protected array $userErrors;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, array $userErrors = [])
    {
        parent::__construct($message, $code, $previous);
        $this->userErrors = $userErrors;
    }

    public function getUserErrors(): array
    {
        return $this->userErrors;
    }
}
