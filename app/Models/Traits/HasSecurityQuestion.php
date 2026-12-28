<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Models\Traits;

use App\Models\Admin\SecurityQuestion;
use Illuminate\Support\Facades\Hash;

trait HasSecurityQuestion
{
    public function securityQuestion()
    {
        return $this->belongsTo(SecurityQuestion::class, 'security_question_id');
    }

    public function hasSecurityQuestion(): bool
    {
        return $this->security_question_id !== null && $this->security_answer !== null;
    }

    public function verifySecurityAnswer(string $answer): bool
    {
        if (! $this->hasSecurityQuestion()) {
            return true;
        }
        $answer = self::normalizeSecurityAnswer($answer);
        $stored = $this->security_answer;
        $hashed = Hash::isHashed($stored);
        $matches = $hashed ? Hash::check($answer, $stored) : hash_equals(self::normalizeSecurityAnswer($stored), $answer);
        if ($matches && (! $hashed || Hash::needsRehash($stored))) {
            $this->replaceStoredSecurityAnswer($answer);
        }

        return $matches;
    }

    public function setSecurityQuestion(int $questionId, string $answer): void
    {
        $this->update([
            'security_question_id' => $questionId,
            'security_answer' => Hash::make(self::normalizeSecurityAnswer($answer)),
        ]);
    }

    public function resetSecurityQuestion(): void
    {
        $this->update([
            'security_question_id' => null,
            'security_answer' => null,
        ]);
    }

    public function setSecurityAnswerAttribute(?string $answer): void
    {
        $this->attributes['security_answer'] = $answer === null || Hash::isHashed($answer)
            ? $answer
            : Hash::make(self::normalizeSecurityAnswer($answer));
    }

    public function hasUnhashedSecurityAnswer(): bool
    {
        return $this->security_answer !== null && ! Hash::isHashed($this->security_answer);
    }

    public function hashStoredSecurityAnswer(): bool
    {
        return $this->hasUnhashedSecurityAnswer()
            && $this->replaceStoredSecurityAnswer(self::normalizeSecurityAnswer($this->security_answer));
    }

    // Written only over the value that was read: an answer changed meanwhile is kept.
    private function replaceStoredSecurityAnswer(string $normalized): bool
    {
        $hash = Hash::make($normalized);
        $written = $this->newQueryWithoutScopes()->toBase()
            ->where($this->getKeyName(), $this->getKey())
            ->where('security_answer', $this->security_answer)
            ->update(['security_answer' => $hash]) === 1;
        if ($written) {
            $this->attributes['security_answer'] = $hash;
            $this->syncOriginalAttribute('security_answer');
        }

        return $written;
    }

    private static function normalizeSecurityAnswer(string $answer): string
    {
        return strtolower(trim($answer));
    }
}
