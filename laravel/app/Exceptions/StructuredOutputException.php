<?php

namespace App\Exceptions;

use RuntimeException;

/** reason：format = 不是约定形状的 JSON；business = 形状正确，但没通过业务检查。 */
final class StructuredOutputException extends RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors)
    {
        parent::__construct('结构化输出未通过检查：'.implode('；', $errors));
    }
}
