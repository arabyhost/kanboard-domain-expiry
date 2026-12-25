<?php

namespace Kanboard\Plugin\DomainExpiry\Lookup;

use Kanboard\Core\Http\Client;
use Kanboard\Core\Http\ClientException;
use Kanboard\Core\Http\InvalidStatusException;

/**
 * Asks a domain's own registry when it expires, over RDAP, the public service that replaced WHOIS.
 */
class Registry
{
    /** The list, kept by IANA, of the registry that answers for each ending. */
    private const LIST = 'https://data.iana.org/rdap/dns.json';

    /** What a registry says about a domain that does not work or is about to be lost. The worst comes first. */
    private const TROUBLE = [
        'delete' => ['pending delete'],
        'redemption' => ['redemption period', 'pending restore'],
        'hold' => ['client hold', 'server hold'],
    ];

    private $http;
    private $servers;

    public function __construct(Client $http)
    {
        $this->http = $http;
    }

    /**
     * @param  string $name the domain itself, or any name under it
     * @return array|null null when the name has no known ending, otherwise domain, expires, registrar, trouble and note
     */
    public function read($name)
    {
        $servers = $this->servers();
        $labels = explode('.', $name);
        $ending = end($labels);

        if ($servers === []) {
            return $this->nothing('unreachable');
        }

        if (! isset($servers[$ending])) {
            // Every ending of two letters is a country's, and so are the ones here in other alphabets. Many countries, and
            // .edu, publish nothing over RDAP.
            return preg_match('/^(?:[a-z]{2}|xn--.+|edu|mil)$/', $ending) ? $this->nothing('unpublished') : null;
        }

        $found = $this->nothing('unknown');

        // shop.example.co.uk: first co.uk, which is nobody's domain, then example.co.uk. Some registries answer for co.uk
        // too, without a date, so an answer like that is only taken when no longer name has one.
        for ($take = 2; $take <= min(count($labels), 4); $take++) {
            $domain = implode('.', array_slice($labels, -$take));

            try {
                $answer = $this->get($servers[$ending].'domain/'.$domain);
            } catch (InvalidStatusException $e) {
                if (in_array($e->getStatusCode(), [400, 404, 422], true)) {
                    continue;
                }

                return $this->nothing('unreachable');
            } catch (ClientException $e) {
                return $this->nothing('unreachable');
            }

            if (($answer['objectClassName'] ?? '') !== 'domain') {
                continue;
            }

            $expires = $this->expiry($answer);
            $found = [
                'domain' => $domain,
                'expires' => $expires,
                'registrar' => $this->registrar($answer),
                'trouble' => $this->trouble($answer),
                'note' => $expires === null ? 'unpublished' : '',
            ];

            if ($expires !== null) {
                break;
            }
        }

        return $found;
    }

    private function nothing($note)
    {
        return ['domain' => null, 'expires' => null, 'registrar' => '', 'trouble' => '', 'note' => $note];
    }

    private function expiry(array $answer)
    {
        foreach ((array) ($answer['events'] ?? []) as $event) {
            if (is_array($event) && ($event['eventAction'] ?? '') === 'expiration') {
                return strtotime((string) ($event['eventDate'] ?? '')) ?: null;
            }
        }

        return null;
    }

    private function registrar(array $answer)
    {
        foreach ((array) ($answer['entities'] ?? []) as $entity) {
            if (is_array($entity) && in_array('registrar', (array) ($entity['roles'] ?? []), true)) {
                foreach ((array) ($entity['vcardArray'][1] ?? []) as $line) {
                    if (is_array($line) && ($line[0] ?? '') === 'fn' && is_string($line[3] ?? null)) {
                        return mb_substr(trim($line[3]), 0, 100, 'UTF-8');
                    }
                }
            }
        }

        return '';
    }

    private function trouble(array $answer)
    {
        $status = array_filter((array) ($answer['status'] ?? []), 'is_string');

        foreach (self::TROUBLE as $trouble => $words) {
            if (array_intersect($words, array_map('strtolower', $status))) {
                return $trouble;
            }
        }

        return '';
    }

    /** @return array the ending and its registry's address; empty when the list could not be read */
    private function servers()
    {
        if ($this->servers !== null) {
            return $this->servers;
        }

        $this->servers = [];

        try {
            // Another list is only for tests.
            $list = $this->get(defined('DOMAIN_EXPIRY_REGISTRIES') ? DOMAIN_EXPIRY_REGISTRIES : self::LIST);
        } catch (ClientException $e) {
            return [];
        }

        foreach ((array) ($list['services'] ?? []) as $service) {
            $addresses = array_values(array_filter((array) ($service[1] ?? []), 'is_string'));
            $secure = array_values(preg_grep('~^https://~', $addresses));
            $address = $secure[0] ?? $addresses[0] ?? null;

            foreach ($address === null ? [] : (array) ($service[0] ?? []) as $ending) {
                $this->servers[strtolower((string) $ending)] = rtrim($address, '/').'/';
            }
        }

        return $this->servers;
    }

    private function get($url)
    {
        $answer = json_decode($this->http->get($url, ['Accept: application/rdap+json, application/json'], true), true);

        if (! is_array($answer)) {
            throw new ClientException('No JSON from '.$url);
        }

        return $answer;
    }
}
