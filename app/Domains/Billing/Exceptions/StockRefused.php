<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use DomainException;

/**
 * A delivery, count or sale the stock rules refuse (ADR 0073). The field
 * names the request field the message belongs to.
 */
final class StockRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function notTheirBranch(): self
    {
        return new self(__('Choose a branch you work at.'), 'branch_id');
    }

    public static function nothingReceived(): self
    {
        return new self(__('Add at least one product and how many came.'), 'lines');
    }

    public static function quantity(): self
    {
        return new self(__('Each quantity is from 1 to 9,999.'), 'lines');
    }

    public static function productArchived(string $product): self
    {
        return new self(__(':product is archived.', ['product' => $product]), 'lines');
    }

    public static function countedBelowZero(): self
    {
        return new self(__('A count can\'t be below zero.'), 'counted');
    }

    public static function notEnough(string $product, int $left, string $branch): self
    {
        return new self(trans_choice('{0} No :product left at :branch.|{1} Only 1 :product left at :branch.|[2,*] Only :count :product left at :branch.', $left, ['product' => $product, 'branch' => $branch]), 'lines');
    }
}
