<?php
/**
 * /tests/Unit/SpaceshipTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\Format;
use DomainMOD\Log;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\ScriptedSpaceship;
use PHPUnit\Framework\TestCase;

/*
 * Spaceship's domain list (paged with take/skip until "total" is reached) and domain details, read from hand-written
 * responses in the shape https://docs.spaceship.dev/ documents, with example names. ScriptedSpaceship answers instead
 * of the network. Any value that can't be read leaves the details empty, so the Domain Queue tries the domain again.
 */
class SpaceshipTest extends TestCase
{
    const LIST_URL = 'https://spaceship.dev/api/v1/domains?take=100&skip=';
    const EMPTY_DETAILS = array('', array(), '', '');

    protected $log;

    protected function spaceship(array $responses)
    {
        $this->log = $this->createMock(Log::class);
        $spaceship = Instance::withoutConstructor(ScriptedSpaceship::class, array('log' => $this->log, 'format' => new Format()));
        $spaceship->responses = $responses;
        return $spaceship;
    }

    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    protected static function page(array $names, $total)
    {
        return json_encode(array('items' => array_map(function ($name) {
            return array('name' => $name, 'unicodeName' => $name, 'autoRenew' => true);
        }, $names), 'total' => $total));
    }

    protected static function details(array $changes = array())
    {
        $details = array_replace_recursive(array(
            'name' => 'example.com',
            'unicodeName' => 'example.com',
            'isPremium' => false,
            'autoRenew' => true,
            'registrationDate' => '2024-03-01T12:00:00.000Z',
            'expirationDate' => '2027-03-01T12:00:00.000Z',
            'lifecycleStatus' => 'registered',
            'privacyProtection' => array('contactForm' => true, 'level' => 'high'),
            'nameservers' => array('provider' => 'custom', 'hosts' => array('ns1.example.net', 'ns2.example.net')),
        ), $changes);
        return json_encode($details);
    }

    public function testEveryPageIsReadUntilTheTotal()
    {
        $spaceship = $this->spaceship(array(self::page(self::names(1, 100), 250), self::page(self::names(101, 200), 250),
            self::page(self::names(201, 250), 250)));

        $this->assertSame(array(250, self::names(1, 250)), $spaceship->getDomainList('key', 'secret'));
        $this->assertSame(array(self::LIST_URL . '0', self::LIST_URL . '100', self::LIST_URL . '200'), $spaceship->urls);
        $this->assertSame(array('key', 'secret'), $spaceship->credentials[0]);
    }

    public function testAnAccountWithNoDomainsIsAnEmptyList()
    {
        $this->assertSame(array(0, array()), $this->spaceship(array(self::page(array(), 0)))->getDomainList('key', 'secret'));
    }

    // a regression test: an empty page before the total was reached ended the list as if it were complete
    public function testAListThatStopsShortIsRetried()
    {
        $spaceship = $this->spaceship(array(self::page(self::names(1, 2), 5), self::page(array(), 5)));

        $this->assertSame(array('', ''), $spaceship->getDomainList('key', 'secret'));
        $this->assertCount(2, $spaceship->urls);
    }

    public function testAFailedOrUnreadableListIsRetried()
    {
        foreach (array(false, '', '<html>', '{"detail":"Unauthorized"}', '{"items":{},"total":1}', '{"items":[]}',
                     '{"items":[],"total":"1"}', '{"items":[{"name":""}],"total":1}', '{"items":[{"name":["x"]}],"total":1}') as $body) {
            $this->assertSame(array('', ''), $this->spaceship(array($body))->getDomainList('key', 'secret'), var_export($body, true));
        }
        // a failure on a later page fails the whole list, rather than finishing with domains missing
        $this->assertSame(array('', ''), $this->spaceship(array(self::page(self::names(1, 100), 150), false))->getDomainList('key', 'secret'));
    }

    public function testDetailsAreRead()
    {
        $spaceship = $this->spaceship(array(self::details()));

        $this->assertSame(array('2027-03-01', array('ns1.example.net', 'ns2.example.net'), '1', '1'),
            $spaceship->getFullInfo('key', 'secret', 'example.com'));
        $this->assertSame(array('https://spaceship.dev/api/v1/domains/example.com'), $spaceship->urls);
    }

    public function testPublicPrivacyAndNoAutoRenewalAreNo()
    {
        $body = self::details(array('autoRenew' => false, 'privacyProtection' => array('level' => 'public')));

        $this->assertSame(array('2027-03-01', array('ns1.example.net', 'ns2.example.net'), '0', '0'),
            $this->spaceship(array($body))->getFullInfo('key', 'secret', 'example.com'));
    }

    public function testNoNameServersGiveThePlaceholders()
    {
        $no_hosts = json_decode(self::details(), true);
        unset($no_hosts['nameservers']['hosts']);
        $empty_hosts = json_decode(self::details(), true);
        $empty_hosts['nameservers']['hosts'] = array();

        foreach (array(json_encode($no_hosts), json_encode($empty_hosts)) as $body) {
            $this->assertSame(array('no.dns-servers.1', 'no.dns-servers.2'),
                $this->spaceship(array($body))->getFullInfo('key', 'secret', 'example.com')[1]);
        }
    }

    public function testAnInternationalDomainIsAskedForInPunycode()
    {
        $spaceship = $this->spaceship(array(self::details(array('name' => 'xn--mnchen-3ya.de', 'unicodeName' => 'münchen.de'))));

        $this->assertSame('2027-03-01', $spaceship->getFullInfo('key', 'secret', 'münchen.de')[0]);
        $this->assertSame(array('https://spaceship.dev/api/v1/domains/xn--mnchen-3ya.de'), $spaceship->urls);
    }

    public function testUnreadableDetailsLeaveTheDomainInTheQueue()
    {
        $bodies = array(
            false,
            '{"detail":"Domain not found"}',
            self::details(array('name' => 'other-example.com')),
            self::details(array('expirationDate' => '')),
            self::details(array('expirationDate' => '2027-02-30T00:00:00.000Z')),
            self::details(array('autoRenew' => 'true')),
            self::details(array('privacyProtection' => array('level' => null))),
            self::details(array('privacyProtection' => array('level' => 'medium'))),
            self::details(array('nameservers' => array('hosts' => 'ns1.example.net'))),
            self::details(array('nameservers' => array('hosts' => array('ns1.example.net', array())))),
        );
        foreach ($bodies as $body) {
            $this->assertSame(self::EMPTY_DETAILS, $this->spaceship(array($body))->getFullInfo('key', 'secret', 'example.com'), var_export($body, true));
        }
    }

    public function testFailuresAreLoggedWithoutTheKey()
    {
        $spaceship = $this->spaceship(array('{"detail":"Not authorized"}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain details', $this->callback(function ($extra) {
            return $extra['Message'] === 'Not authorized' && !in_array('super-secret-api-key', $extra, true);
        }));

        $spaceship->getFullInfo('super-secret-api-key', 'secret', 'example.com');
    }

} //@formatter:on
