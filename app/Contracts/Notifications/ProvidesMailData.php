<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Contracts\Notifications;

/**
 * A model that can hand a mail template the data it is allowed to read.
 *
 * Separate from HasNotifiableVariablesInterface on purpose: that one declares the
 * percent-wrapped variables a staff member may drop into a mass mailing, which is
 * a different question from what a transactional template may read. A model can
 * answer one without answering the other.
 *
 * Two rules make this contract worth having:
 *
 * - Scalars, lists and nested arrays only. Handing back a model would put a
 *   template one property away from everything that model can reach.
 * - Formatting happens here, not in the template. Prices, dates and translations
 *   depend on the recipient's locale, which a template has no way to know.
 */
interface ProvidesMailData
{
    /**
     * @param  string|null  $locale  the locale the template is written in
     * @return array<string, mixed>
     */
    public function toMailData(?string $locale = null): array;
}
