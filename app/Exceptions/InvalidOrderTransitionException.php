<?php

namespace App\Exceptions;

use App\Enums\OrderStatus;
use RuntimeException;

class InvalidOrderTransitionException extends RuntimeException
{
    public function __construct(
        public readonly OrderStatus $from,
        public readonly OrderStatus $to,
    ) {
        parent::__construct("Status order tidak dapat berubah dari '{$from->value}' menjadi '{$to->value}'.");
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [
            'from_status' => $this->from->value,
            'to_status' => $this->to->value,
            'allowed' => array_map(
                fn (OrderStatus $status): string => $status->value,
                $this->from->allowedTransitions(),
            ),
        ];
    }
}
