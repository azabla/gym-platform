<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Exceptions;

use DomainException;

/**
 * Something the rules of leads and trials refuse (ADR 0075). The field
 * names the request field the message belongs to.
 */
final class LeadRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function alreadyAMember(string $name): self
    {
        return new self(__(':name is already a member with a membership now.', ['name' => $name]), 'phone');
    }

    public static function followUpPassed(): self
    {
        return new self(__('The follow-up day can\'t be before today.'), 'next_follow_up_on');
    }

    public static function closed(): self
    {
        return new self(__('This lead has joined or is lost. Reopen it first.'), 'lead');
    }

    public static function notClosed(): self
    {
        return new self(__('This lead is still open.'), 'lead');
    }

    public static function notLost(): self
    {
        return new self(__('Only a lost lead can be reopened.'), 'lead');
    }

    public static function anotherOpenLead(): self
    {
        return new self(__('Another open lead has this phone number.'), 'phone');
    }

    public static function notAtBranch(): self
    {
        return new self(__('Choose a branch you work at.'), 'branch_id');
    }

    public static function cannotFollowUp(): self
    {
        return new self(__('Choose a staff member who works with leads at the lead\'s branch.'), 'assigned_staff_id');
    }

    public static function trialAlreadyHad(): self
    {
        return new self(__('This phone number already had a free trial.'), 'lead');
    }

    public static function noTrialPlan(): self
    {
        return new self(__('Choose a plan for trials. Owners mark one in Plans.'), 'plan_id');
    }
}
