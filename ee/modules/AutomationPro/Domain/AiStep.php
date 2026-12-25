<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Ai\Gateway;
use App\Automation\Done;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The step of a rule that asks AI (PRD-AI-07). Its answer is a word for the
 * steps after it; what leaves the company with that word waits until a
 * person approved it (PRD-AI-06).
 */
final class AiStep
{
    public const string USE = 'automation_pro.steps';

    public const array WAYS = ['classify', 'summarize', 'extract', 'draft', 'translate'];

    public function __construct(private readonly Gateway $gateway) {}

    /** Only who an administrator trusts with it puts AI into a rule that runs by itself. */
    public function offered(User $user): bool
    {
        return $user->can('ai.automate') && $this->gateway->available($user, self::USE);
    }

    public function take(string $way, string $text, string $about, string $language, User $as, ?string $ruleId, bool $trial): Done
    {
        abort_unless(in_array($way, self::WAYS, true), 404);
        $choices = array_values(array_filter(array_map(trim(...), explode(',', $about)), fn (string $c): bool => $c !== ''));
        if ($way === 'classify' && count($choices) < 2) {
            throw ValidationException::withMessages(['about' => __('automation_pro:ai.choices_missing')]);
        }
        if ($way !== 'summarize' && $way !== 'translate' && $about === '') {
            throw ValidationException::withMessages(['about' => __('automation_pro:ai.about_missing')]);
        }
        if ($way === 'translate' && $language === '') {
            throw ValidationException::withMessages(['language' => __('automation_pro:ai.language_missing')]);
        }
        // A rule saved before words were refused here: they would stand in the instruction unfilled.
        if (str_contains($about, '{{')) {
            throw ValidationException::withMessages(['about' => __('automation:errors.no_words')]);
        }
        $name = (string) __("automation_pro:ai.way.{$way}");
        if ($trial) {
            // A trial costs nothing and sends nothing.
            return new Done((string) __('automation_pro:ai.would', ['way' => $name]), values: ['ai.answer' => $way === 'classify' ? $choices[0] : (string) __('automation_pro:ai.sample'), 'ai.request' => '', 'ai.checked' => '']);
        }
        if (! $this->offered($as)) {
            throw ValidationException::withMessages(['ai' => __('core:ai.off')]);
        }
        // The language of the run, which is none that nobody has read (S-1773).
        $locale = $language === '' ? app()->getLocale() : $language;
        $answer = $this->gateway->ask($as, self::USE, ['rules' => $text], (string) __("automation_pro:ai.task.{$way}", ['about' => $about], $locale), $locale, [], $ruleId);
        $said = $way === 'classify'
            ? array_find($choices, fn (string $c): bool => mb_strtolower($c) === mb_strtolower(trim($answer->text, " \n.\"'"))) ?? throw ValidationException::withMessages(['ai' => __('automation_pro:ai.no_choice')])
            : mb_substr($answer->text, 0, 5000);

        return new Done((string) __('automation_pro:ai.did', ['way' => $name, 'text' => mb_strimwidth($said, 0, 120, '...')]), values: ['ai.answer' => $said, 'ai.request' => $answer->request, 'ai.checked' => '', 'ai.refused' => '', 'ai.free' => $way === 'classify' ? '' : '1']);
    }
}
