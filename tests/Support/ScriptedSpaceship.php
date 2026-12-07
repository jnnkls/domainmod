<?php
/**
 * /tests/Support/ScriptedSpaceship.php
 *
 * This file is part of DomainMOD, an open source domain and internet asset manager.
 * Copyright (c) 2010-2026 Greg Chetcuti <greg@chetcuti.com>
 *
 * Project: http://domainmod.org   Author: https://greg.ca
 *
 * DomainMOD is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later
 * version.
 *
 * DomainMOD is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with DomainMOD. If not, see
 * http://www.gnu.org/licenses/.
 *
 */
//@formatter:off
namespace DomainMOD\Tests\Support;

use DomainMOD\Spaceship;

// Spaceship with no network: apiCall() answers from a script of bodies in order (false for a failed call) and records
// each URL and the credentials it was given.
class ScriptedSpaceship extends Spaceship
{
    public $responses = array();
    public $urls = array();
    public $credentials = array();

    public function apiCall($api_key, $api_secret, $full_url)
    {
        $this->urls[] = $full_url;
        $this->credentials[] = array($api_key, $api_secret);
        if (!$this->responses) throw new \RuntimeException('No scripted response left for ' . $full_url);
        return array_shift($this->responses);
    }

} //@formatter:on
