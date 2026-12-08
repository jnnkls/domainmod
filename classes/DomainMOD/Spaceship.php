<?php
/**
 * /classes/DomainMOD/Spaceship.php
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
namespace DomainMOD;

/*
 * Spaceship's API (https://docs.spaceship.dev/). An API key with the domains:read scope is enough. The key and secret
 * go in request headers, never the URL.
 */
class Spaceship
{
    public $format;
    public $log;

    // Spaceship returns its domain list in pages of at most 100, and a cap on how many pages to read (10,000 domains)
    // in case the list of pages never ends
    const PAGE_SIZE = 100;
    const MAX_PAGES = 100;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.spaceship');
    }

    public function getApiUrl($domain, $command, $skip = 0)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://spaceship.dev/api/v1';

        if ($command == 'domainlist') {
            return $base_url . '/domains?' . http_build_query(array('take' => self::PAGE_SIZE, 'skip' => $skip));
        } elseif ($command == 'info') {
            return $base_url . '/domains/' . rawurlencode($domain);
        } else {
            return _('Unable to build API URL');
        }
    }

    // The response body, or false if the call failed or Spaceship answered with anything but 200
    public function apiCall($api_key, $api_secret, $full_url)
    {
        $handle = HttpClient::init($full_url);
        curl_setopt($handle, CURLOPT_HTTPHEADER, array(
            'X-API-Key: ' . $api_key,
            'X-API-Secret: ' . $api_secret,
            'Accept: application/json'));
        $result = HttpClient::exec($handle, 'Spaceship API');
        if ($result !== false && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
            $this->logFailure('Spaceship API returned HTTP ' . curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                RegistrarResponse::parseJson($result), $api_key);
            return false;
        }
        return $result;
    }

    public function getDomainList($api_key, $api_secret)
    {
        $domain_list = array();
        $domain_count = 0;
        $skip = 0;
        $total = 1;

        for ($page = 0; $skip < $total; $page++) {

            if ($page >= self::MAX_PAGES) {

                $this->logFailure('Unable to get domain list (the list of pages did not end)', null, $api_key);
                return array('', '');

            }

            $api_results = $this->apiCall($api_key, $api_secret, $this->getApiUrl('', 'domainlist', $skip));
            $array_results = RegistrarResponse::parseJson($api_results);
            $total = RegistrarResponse::get($array_results, 'total');

            // confirm that the api call was successful. Without the total, a list that's only partly read could look
            // complete
            if (!RegistrarResponse::isJsonListAt($api_results, 'items') || !is_int($total) || $total < 0) {

                $this->logFailure('Unable to get domain list', $array_results, $api_key);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $items = RegistrarResponse::get($array_results, 'items');
            foreach ($items as $item) {

                $domain = RegistrarResponse::text(RegistrarResponse::get($item, 'name'));
                if ($domain === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // one unreadable record fails the whole list (it's retried), rather than finishing with domains missing
                    return array('', '');

                }
                $domain_list[] = $domain;
                $domain_count++;

            }

            $skip += count($items);

            // an empty page before the total is reached means the list changed or was cut short, so it's retried
            // rather than imported as complete
            if (!$items && $skip < $total) {

                $this->logFailure('Unable to get domain list (fewer domains than the total)', null, $api_key);
                return array('', '');

            }

        }

        return array($domain_count, $domain_list);
    }

    public function getFullInfo($api_key, $api_secret, $domain)
    {
        $empty = array('', array(), '', '');

        $api_results = $this->apiCall($api_key, $api_secret, $this->getApiUrl($domain, 'info'));
        $details = RegistrarResponse::parseJson($api_results);

        if (!Domain::sameDomain(RegistrarResponse::text(RegistrarResponse::get($details, 'name')), $domain)) {

            $this->logFailure('Unable to get domain details', $details, $api_key, $domain);
            return $empty;

        }

        // every value must be readable, or the domain would be imported with wrong settings. A failure leaves the
        // details empty, so the Domain Queue tries the domain again later
        $expiration_date = $this->processExpiry(RegistrarResponse::text(RegistrarResponse::get($details, 'expirationDate')));
        $autorenew = RegistrarResponse::get($details, 'autoRenew');
        $privacy_level = RegistrarResponse::text(RegistrarResponse::get($details, 'privacyProtection', 'level'));
        $hosts = RegistrarResponse::get($details, 'nameservers', 'hosts') ?? array();

        if ($expiration_date === '' || !is_bool($autorenew) || !in_array($privacy_level, array('public', 'high'), true) || !is_array($hosts)
            || count($hosts) !== count(array_filter($hosts, 'is_string'))) {

            $this->logFailure('Unable to get domain details (unreadable expiry date, DNS servers, privacy or auto renewal status)', null, $api_key, $domain);
            return $empty;

        }

        return array($expiration_date, $this->processDns($hosts), $this->processPrivacy($privacy_level),
            $autorenew ? '1' : '0');
    }

    public function processExpiry($expiry_result)
    {
        // a real date (YYYY-MM-DD) at the start of Spaceship's UTC timestamp (2027-01-01T00:00:00.000Z), or ''
        $expiration_date = substr($expiry_result, 0, 10);
        $date_parts = explode('-', $expiration_date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiration_date)
            || !checkdate((int) $date_parts[1], (int) $date_parts[2], (int) $date_parts[0])) {
            return '';
        }
        return $expiration_date;
    }

    public function processDns($dns_result)
    {
        $dns_servers = array_values(array_filter($dns_result));
        return $dns_servers ? $dns_servers : array('no.dns-servers.1', 'no.dns-servers.2');
    }

    public function processPrivacy($privacy_level)
    {
        // Spaceship's privacy levels are "public" (off) and "high" (on), and getFullInfo() refuses any other
        return $privacy_level === 'high' ? '1' : '0';
    }

    protected function logFailure($log_message, $array_results, $api_key, $domain = '')
    {
        $log_extra = array();
        if ($domain !== '') $log_extra['Domain'] = $domain;
        $log_extra['API Key'] = $this->format->obfusc($api_key);
        // Spaceship's errors are application/problem+json with the reason in "detail"
        $api_message = RegistrarResponse::text(RegistrarResponse::get($array_results, 'detail'));
        if ($api_message !== '') $log_extra['Message'] = $api_message;
        $this->log->error($log_message, $log_extra);
    }

} //@formatter:on
