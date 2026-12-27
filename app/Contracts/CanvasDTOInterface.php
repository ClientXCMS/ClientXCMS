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

namespace App\Contracts;

interface CanvasDTOInterface
{
    public function getLabels();

    public function getColors();

    public function isEmpty();

    public function getValues();

    public function getTitles();
}
