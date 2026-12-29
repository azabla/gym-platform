<?php

declare(strict_types=1);

namespace App\Dashboards;

/**
 * Something wrong with the system itself, for platform admins (ADR 0084). It
 * names no gym and no person.
 */
final readonly class SystemProblem
{
    /**
     * @param  string  $key  the same for the same problem, each time it is found
     * @param  string  $problem  its text's key under sms.problems
     * @param  array<string, int|string>  $details  what the text is filled in with
     */
    public function __construct(
        public string $key,
        public string $problem,
        public array $details = [],
    ) {}

    /**
     * What is wrong, in a sentence.
     */
    public function text(string $language = 'en'): string
    {
        return trans_choice("sms.problems.{$this->problem}", (int) ($this->details['count'] ?? 1), $this->details, $language);
    }
}
