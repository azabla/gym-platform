<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Sms;

/**
 * A text that goes even when its gym has no SMS left this month, and is
 * counted all the same (ADR 0084): a way to pay, or what someone must be told.
 */
interface SentPastTheLimit {}
