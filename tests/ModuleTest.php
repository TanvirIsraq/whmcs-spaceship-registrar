<?php

/**
 * Offline tests for the Spaceship registrar module.
 *
 * Every mocked answer follows the Spaceship API definition at
 * https://docs.spaceship.dev (request and response field names, status
 * codes, async operation header). Run: php tests/ModuleTest.php
 *
 * Works in both the premium and the free repository; premium-only checks
 * are skipped when lib/Spaceship/Premium/ is absent.
 */

// ── Minimal WHMCS stand-ins ──────────────────────────────────────────────────
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
namespace WHMCS\Domains\DomainLookup {
    class SearchResult
    {
        const STATUS_REGISTERED = 'registered';
        const STATUS_NOT_REGISTERED = 'available for registration';
        const STATUS_RESERVED = 'reserved';
        const STATUS_UNKNOWN = 'unknown';
        const STATUS_TLD_NOT_SUPPORTED = 'tld not supported';

        public $sld;
        public $tld;
        public $status;
        public $premium = false;
        public $premiumCostPricing = [];

        public function __construct($sld, $tld)
        {
            $this->sld = $sld;
            $this->tld = \ltrim($tld, '.');
        }
        public function setStatus($status)
        {
            $this->status = $status;
        }
        public function setPremiumDomain($premium)
        {
            $this->premium = (bool) $premium;
        }
        public function setPremiumCostPricing($pricing)
        {
            $this->premiumCostPricing = $pricing;
        }
        public function getDomain()
        {
            return $this->sld . '.' . $this->tld;
        }
    }

    class ResultsList extends \ArrayObject
    {
    }
}

namespace WHMCS\Database {
    /** In-memory stand-in for the cache table. */
    class Capsule
    {
        public static $rows = [];

        public static function schema()
        {
            return new class {
                public function hasTable($t)
                {
                    return true;
                }
                public function create($t, $cb)
                {
                }
            };
        }

        public static function table($t)
        {
            return new CapsuleQuery();
        }
    }

    class CapsuleQuery
    {
        private $wheres = [];

        public function where($col, $op, $value = null)
        {
            if (\func_num_args() === 2) {
                $value = $op;
                $op = '=';
            }
            $this->wheres[] = [$col, $op, $value];
            return $this;
        }

        private function matches($row)
        {
            foreach ($this->wheres as $w) {
                list($col, $op, $value) = $w;
                $v = $row[$col];
                if ($op === '=' && $v != $value) {
                    return false;
                }
                if ($op === '>' && !($v > $value)) {
                    return false;
                }
                if ($op === 'not like' && \preg_match(self::likeToRegex($value), $v)) {
                    return false;
                }
            }
            return true;
        }

        private static function likeToRegex($pattern)
        {
            $regex = '';
            for ($i = 0; $i < \strlen($pattern); $i++) {
                $ch = $pattern[$i];
                if ($ch === '\\' && $i + 1 < \strlen($pattern)) {
                    $regex .= \preg_quote($pattern[++$i], '/');
                } elseif ($ch === '%') {
                    $regex .= '.*';
                } elseif ($ch === '_') {
                    $regex .= '.';
                } else {
                    $regex .= \preg_quote($ch, '/');
                }
            }
            return '/^' . $regex . '$/s';
        }

        public function first()
        {
            foreach (Capsule::$rows as $row) {
                if ($this->matches($row)) {
                    return (object) $row;
                }
            }
            return null;
        }

        public function updateOrInsert($keys, $values)
        {
            foreach (Capsule::$rows as $i => $row) {
                if ($row['domain_name'] === $keys['domain_name'] && $row['cache_key'] === $keys['cache_key']) {
                    Capsule::$rows[$i] = \array_merge($row, $values);
                    return true;
                }
            }
            Capsule::$rows[] = \array_merge($keys, $values);
            return true;
        }

        public function delete()
        {
            Capsule::$rows = \array_values(\array_filter(Capsule::$rows, function ($row) {
                return !$this->matches($row);
            }));
        }
    }
}

namespace JobFew\Premium {
    /** Licence bridge stand-in; $active decides the licence state. */
    class Bridge
    {
        public static $active = false;

        public static function getLicenseStatus($params, $force, $ids)
        {
            return ['active' => self::$active];
        }

        public static function getStatusUIMetadata($config, $ids, $variations)
        {
            return ['badge' => '', 'status_line' => '', 'active' => self::$active];
        }
    }
}

namespace {
    use Spaceship\ApiClient;

    if (!\defined('WHMCS')) {
        \define('WHMCS', true);
    }
    \define('SPACESHIP_NO_SLEEP', true);

    // Captures module log calls so the secret mask can be checked
    $loggedCalls = [];
    function logModuleCall($module, $action, $request, $response, $processed = '', $replace = [])
    {
        global $loggedCalls;
        $loggedCalls[] = ['action' => $action, 'request' => $request, 'replace' => $replace];
    }

    // Must exist before spaceship.php is loaded (it only defines the real one if missing)
    function _spaceship_get_client($params)
    {
        global $mockClient;
        return $mockClient;
    }

    require_once __DIR__ . '/../spaceship.php';

    /**
     * Records requests and answers them from queued responses.
     */
    class MockApiClient extends ApiClient
    {
        public $requests = [];
        private $responses = [];
        private $headers = [];

        public function __construct()
        {
            parent::__construct('test_key', 'test_secret', false);
        }

        /** Queue a response; several for the same call are returned in order. */
        public function on($method, $endpoint, $body, $code = 200, $headers = [])
        {
            $this->responses[$method . ' ' . $endpoint][] = ['body' => $body, 'code' => $code, 'headers' => $headers];
        }

        public function request($method, $endpoint, $params = [], $action = '')
        {
            $this->requests[] = ['method' => $method, 'endpoint' => $endpoint, 'params' => $params];
            $key = $method . ' ' . $endpoint;
            if (empty($this->responses[$key])) {
                throw new \Exception("No mock response for $key");
            }
            $r = \count($this->responses[$key]) > 1 ? \array_shift($this->responses[$key]) : $this->responses[$key][0];
            $this->headers = \array_change_key_case($r['headers'], CASE_LOWER);
            if ($r['code'] >= 400) {
                throw new \Exception("Spaceship API Error ({$r['code']}): " . ApiClient::errorMessage($r['body']));
            }
            return $r['body'];
        }

        public function getLastHeader($name)
        {
            $name = \strtolower($name);
            return isset($this->headers[$name]) ? $this->headers[$name] : null;
        }

        public function sent($method, $endpoint)
        {
            return \array_values(\array_filter($this->requests, function ($r) use ($method, $endpoint) {
                return $r['method'] === $method && $r['endpoint'] === $endpoint;
            }));
        }
    }

    $failures = 0;
    $passes = 0;

    function check($label, $condition, $detail = '')
    {
        global $failures, $passes;
        if ($condition) {
            $passes++;
            echo "[PASS] $label\n";
        } else {
            $failures++;
            echo "[FAIL] $label" . ($detail !== '' ? ": $detail" : '') . "\n";
        }
    }

    function fresh()
    {
        global $mockClient, $spaceshipContactCache;
        $mockClient = new MockApiClient();
        $spaceshipContactCache = [];
        \WHMCS\Database\Capsule::$rows = [];
        \JobFew\Premium\Bridge::$active = false;
        return $mockClient;
    }

    $base = ['APIKey' => 'k', 'APISecret' => 's', 'TestMode' => '', 'domainname' => 'example.com'];
    $contactId = 'A1b2C3d4E5f6G7h8I9j0K1l2M3n4';
    $hasPremium = \file_exists(__DIR__ . '/../lib/Spaceship/Premium/SearchEnhancer.php');

    function contactParams($overrides = [])
    {
        $p = [];
        foreach (['', 'admin', 'tech', 'billing'] as $t) {
            $p["{$t}firstname"] = 'José';
            $p["{$t}lastname"] = "O'Neil";
            $p["{$t}companyname"] = 'Acme Ltd';
            $p["{$t}email"] = 'jose@example.com';
            $p["{$t}address1"] = '10 Downing St.';
            $p["{$t}address2"] = '';
            $p["{$t}city"] = 'London';
            $p["{$t}country"] = 'GB';
            $p["{$t}fullstate"] = 'Greater London';
            $p["{$t}postcode"] = 'SW1A 2AA';
            $p["{$t}phonenumberformatted"] = '+44.2079460018';
        }
        return \array_merge($p, $overrides);
    }

    echo "Running Spaceship module tests...\n";

    // ── Config ──────────────────────────────────────────────────────────────
    fresh();
    $config = spaceship_getConfigArray();
    check('getConfigArray has API key field', isset($config['APIKey']));

    // ── ApiClient error message keeps per-field details ─────────────────────
    $msg = ApiClient::errorMessage(['detail' => 'Validation failed', 'data' => [['field' => 'phone', 'details' => 'Invalid format']]]);
    check('errorMessage includes data[] details', $msg === 'Validation failed (phone: Invalid format)', $msg);
    check('errorMessage without body', ApiClient::errorMessage(null) === 'Unknown API Error');

    // ── CheckAvailability: documented domains[] / result answer ─────────────
    $client = fresh();
    $client->on('POST', '/domains/available', ['domains' => [
        ['domain' => 'acme.com', 'result' => 'available', 'premiumPricing' => []],
        ['domain' => 'acme.net', 'result' => 'taken', 'premiumPricing' => []],
        ['domain' => 'acme.co.uk', 'result' => 'available', 'premiumPricing' => []],
        ['domain' => 'acme.zz', 'result' => 'tldNotSupported', 'premiumPricing' => []],
        ['domain' => 'acme.io', 'result' => 'available', 'premiumPricing' => [
            ['operation' => 'register', 'price' => 1200.5, 'currency' => 'USD'],
            ['operation' => 'renew', 'price' => 40, 'currency' => 'USD'],
        ]],
    ]]);
    $r = spaceship_CheckAvailability($base + ['searchTerm' => 'Acme', 'tldsToInclude' => ['.com', '.net', '.co.uk', '.zz', '.io'], 'isOverride' => false, 'premiumEnabled' => true]);
    $byName = [];
    foreach ($r as $item) {
        $byName[$item->getDomain()] = $item;
    }
    $req = $client->sent('POST', '/domains/available');
    check('CheckAvailability sends lowercase FQDNs', isset($req[0]) && $req[0]['params']['domains'] === ['acme.com', 'acme.net', 'acme.co.uk', 'acme.zz', 'acme.io']);
    check('CheckAvailability returns all results', \count($byName) === 5, 'got ' . \count($byName));
    check('available -> not registered', isset($byName['acme.com']) && $byName['acme.com']->status === 'available for registration');
    check('taken -> registered', isset($byName['acme.net']) && $byName['acme.net']->status === 'registered');
    check('multi-label TLD split at first dot', isset($byName['acme.co.uk']) && $byName['acme.co.uk']->sld === 'acme' && $byName['acme.co.uk']->tld === 'co.uk');
    check('tldNotSupported mapped', isset($byName['acme.zz']) && $byName['acme.zz']->status === 'tld not supported');
    check('unlicensed premium name is reserved, not sold at standard price', isset($byName['acme.io']) && $byName['acme.io']->status === 'reserved');

    // Premium list without a usable register price -> reserved, even when licensed
    $client = fresh();
    \JobFew\Premium\Bridge::$active = true;
    $client->on('POST', '/domains/available', ['domains' => [
        ['domain' => 'acme.ai', 'result' => 'available', 'premiumPricing' => [['operation' => 'renew', 'price' => 80, 'currency' => 'USD']]],
        ['domain' => 'acme.me', 'result' => 'available', 'premiumPricing' => [['operation' => 'register', 'price' => 0, 'currency' => 'USD']]],
    ]]);
    $r = \iterator_to_array(spaceship_CheckAvailability($base + ['searchTerm' => 'acme', 'tldsToInclude' => ['.ai', '.me'], 'premiumEnabled' => true]));
    check('premium name without a register price is reserved', $r[0]->status === 'reserved' && $r[1]->status === 'reserved' && !$r[0]->premium);

    // Batches of 20
    $client = fresh();
    $client->on('POST', '/domains/available', ['domains' => []]);
    $tlds = [];
    for ($i = 0; $i < 25; $i++) {
        $tlds[] = '.t' . $i;
    }
    spaceship_CheckAvailability($base + ['searchTerm' => 'acme', 'tldsToInclude' => $tlds]);
    $req = $client->sent('POST', '/domains/available');
    check('CheckAvailability sends at most 20 domains per call', \count($req) === 2 && \count($req[0]['params']['domains']) === 20 && \count($req[1]['params']['domains']) === 5);

    // Error path returns the WHMCS error array (no fatal)
    $client = fresh();
    $client->on('POST', '/domains/available', ['detail' => 'Unauthorized'], 401);
    $r = spaceship_CheckAvailability($base + ['searchTerm' => 'acme', 'tldsToInclude' => ['.com']]);
    check('CheckAvailability API error returns [error]', \is_array($r) && isset($r['error']) && \strpos($r['error'], '401') !== false);

    if ($hasPremium) {
        // Licensed + premium enabled in WHMCS -> premium cost pricing with markup
        $client = fresh();
        \JobFew\Premium\Bridge::$active = true;
        $client->on('POST', '/domains/available', ['domains' => [
            ['domain' => 'acme.io', 'result' => 'available', 'premiumPricing' => [
                ['operation' => 'register', 'price' => 100, 'currency' => 'USD'],
                ['operation' => 'renew', 'price' => 50, 'currency' => 'USD'],
            ]],
            ['domain' => 'acme.com', 'result' => 'available', 'premiumPricing' => []],
        ]]);
        $r = spaceship_CheckAvailability($base + ['searchTerm' => 'acme', 'tldsToInclude' => ['.io', '.com'], 'premiumEnabled' => true, 'PremiumMarkup' => '10']);
        $items = \iterator_to_array($r);
        $io = $items[0];
        check('licensed premium name is available', $io->status === 'available for registration');
        check('premium cost pricing set with markup', $io->premium && $io->premiumCostPricing === ['register' => 110.0, 'renew' => 55.0, 'CurrencyCode' => 'USD'], \json_encode($io->premiumCostPricing));
        check('empty premiumPricing is a standard name', $items[1]->premium === false && $items[1]->status === 'available for registration');

        // Licensed but premium domains disabled in WHMCS -> reserved
        $client = fresh();
        \JobFew\Premium\Bridge::$active = true;
        $client->on('POST', '/domains/available', ['domains' => [
            ['domain' => 'acme.io', 'result' => 'available', 'premiumPricing' => [['operation' => 'register', 'price' => 100, 'currency' => 'USD']]],
        ]]);
        $r = spaceship_CheckAvailability($base + ['searchTerm' => 'acme', 'tldsToInclude' => ['.io'], 'premiumEnabled' => false]);
        $items = \iterator_to_array($r);
        check('premium name reserved when WHMCS premium domains are off', $items[0]->status === 'reserved');
    }

    // ── Contacts ────────────────────────────────────────────────────────────
    $data = _spaceship_prepare_contact_data(contactParams(), 'registrant');
    check('UK postcode keeps its letters', $data['postalCode'] === 'SW1A 2AA', $data['postalCode']);
    check('accented first name converted to ASCII', $data['firstName'] === 'Jose', $data['firstName']);
    check('apostrophe kept in last name', $data['lastName'] === "O'Neil");
    check('phone in +CC.NUMBER format', $data['phone'] === '+44.2079460018');
    $data = _spaceship_prepare_contact_data(contactParams(['phonenumberformatted' => '', 'phonenumber' => '020 7946 0018', 'phonecc' => '44']), 'registrant');
    check('phone built from calling code and national number', $data['phone'] === '+44.2079460018', $data['phone']);
    $data = _spaceship_prepare_contact_data(contactParams(['fullstate' => '', 'state' => '09', 'postcode' => '', 'companyname' => '']), 'registrant');
    check('state without letters and empty optional fields are left out', !isset($data['stateProvince']) && !isset($data['postalCode']) && !isset($data['organization']), \json_encode($data));
    $data = _spaceship_prepare_contact_data(contactParams(['postcode' => 'K1A 0B1', 'country' => 'CA']), 'registrant');
    check('Canadian postcode keeps its letters', $data['postalCode'] === 'K1A 0B1');

    // ── RegisterDomain: documented body, async operation, nameservers after ─
    $client = fresh();
    $client->on('PUT', '/contacts', ['contactId' => $contactId]);
    $client->on('POST', '/domains/example.com', null, 202, ['spaceship-async-operationid' => 'op123']);
    $client->on('GET', '/async-operations/op123', ['status' => 'pending', 'type' => 'domainRegistration', 'createdAt' => '2026-12-22T10:00:00Z']);
    $client->on('GET', '/async-operations/op123', ['status' => 'success', 'type' => 'domainRegistration', 'createdAt' => '2026-12-22T10:00:00Z']);
    $client->on('PUT', '/domains/example.com/nameservers', ['provider' => 'custom', 'hosts' => ['ns1.host.test', 'ns2.host.test']]);
    $r = spaceship_RegisterDomain($base + contactParams(['regperiod' => 2, 'ns1' => 'ns1.host.test', 'ns2' => 'NS2.host.test.', 'idprotection' => true]));
    check('RegisterDomain succeeds', isset($r['success']), \json_encode($r));
    $reg = $client->sent('POST', '/domains/example.com');
    $body = $reg[0]['params'] ?? [];
    check('register body has only documented fields', \array_keys($body) === ['autoRenew', 'years', 'privacyProtection', 'contacts'], \json_encode(\array_keys($body)));
    check('register privacyProtection is {level, userConsent}', ($body['privacyProtection'] ?? null) === ['level' => 'high', 'userConsent' => true]);
    check('register years is an integer', ($body['years'] ?? null) === 2);
    check('contacts saved with PUT /contacts', \count($client->sent('PUT', '/contacts')) >= 1 && \count($client->sent('POST', '/contacts')) === 0);
    $ns = $client->sent('PUT', '/domains/example.com/nameservers');
    check('nameservers set with PUT /nameservers after registration', \count($ns) === 1 && $ns[0]['params'] === ['provider' => 'custom', 'hosts' => ['ns1.host.test', 'ns2.host.test']], \json_encode($ns));
    check('pending nameservers cleared after applying', \Spaceship\Cache::get('example.com', 'pending_nameservers') === null);

    // Registration still pending -> nameservers applied by the next Sync
    $client = fresh();
    $client->on('PUT', '/contacts', ['contactId' => $contactId]);
    $client->on('POST', '/domains/example.com', null, 202, ['spaceship-async-operationid' => 'op456']);
    $client->on('GET', '/async-operations/op456', ['status' => 'pending', 'type' => 'domainRegistration', 'createdAt' => '2026-12-22T10:00:00Z']);
    $r = spaceship_RegisterDomain($base + contactParams(['regperiod' => 1, 'ns1' => 'ns1.host.test', 'ns2' => 'ns2.host.test']));
    check('pending registration still reports success', isset($r['success']));
    check('no nameserver call while registration is pending', \count($client->sent('PUT', '/domains/example.com/nameservers')) === 0);
    check('nameservers kept for later', \Spaceship\Cache::get('example.com', 'pending_nameservers') === ['ns1.host.test', 'ns2.host.test']);
    \Spaceship\Cache::clear('example.com');
    check('Cache::clear keeps pending work', \Spaceship\Cache::get('example.com', 'pending_nameservers') !== null);
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'expirationDate' => '2027-12-22T10:00:00.000Z', 'lifecycleStatus' => 'registered', 'privacyProtection' => ['contactForm' => true, 'level' => 'public'], 'nameservers' => ['provider' => 'basic', 'hosts' => ['launch1.spaceship.net', 'launch2.spaceship.net']], 'contacts' => ['registrant' => $contactId], 'eppStatuses' => []]);
    $client->on('PUT', '/domains/example.com/nameservers', ['provider' => 'custom', 'hosts' => ['ns1.host.test', 'ns2.host.test']]);
    $sync = spaceship_Sync($base);
    check('Sync maps expiry and status', ($sync['expirydate'] ?? '') === '2027-12-22' && $sync['active'] === true, \json_encode($sync));
    check('Sync applies pending nameservers', \count($client->sent('PUT', '/domains/example.com/nameservers')) === 1);

    // Failed registration is reported
    $client = fresh();
    $client->on('PUT', '/contacts', ['contactId' => $contactId]);
    $client->on('POST', '/domains/example.com', null, 202, ['spaceship-async-operationid' => 'op789']);
    $client->on('GET', '/async-operations/op789', ['status' => 'failed', 'type' => 'domainRegistration', 'details' => 'Domain is not available', 'createdAt' => '2026-12-22T10:00:00Z']);
    $r = spaceship_RegisterDomain($base + contactParams(['regperiod' => 1, 'ns1' => 'ns1.host.test', 'ns2' => 'ns2.host.test']));
    check('failed async registration returns error', isset($r['error']) && \strpos($r['error'], 'Domain is not available') !== false, \json_encode($r));

    // ── RenewDomain: currentExpirationDate ─────────────────────────────────
    $client = fresh();
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'expirationDate' => '2027-01-05T08:00:00.000Z', 'lifecycleStatus' => 'registered']);
    $client->on('POST', '/domains/example.com/renew', null, 202, ['spaceship-async-operationid' => 'opr']);
    $r = spaceship_RenewDomain($base + ['regperiod' => 1]);
    $renew = $client->sent('POST', '/domains/example.com/renew');
    check('RenewDomain sends years and currentExpirationDate', isset($r['success']) && ($renew[0]['params'] ?? null) === ['years' => 1, 'currentExpirationDate' => '2027-01-05T08:00:00.000Z'], \json_encode($renew));

    // ── TransferDomain: privacyProtection, no years ─────────────────────────
    $client = fresh();
    $client->on('PUT', '/contacts', ['contactId' => $contactId]);
    $client->on('POST', '/domains/example.com/transfer', null, 202, ['spaceship-async-operationid' => 'opt']);
    $r = spaceship_TransferDomain($base + contactParams(['eppcode' => 'abc_123_xyz']));
    $t = $client->sent('POST', '/domains/example.com/transfer');
    $body = $t[0]['params'] ?? [];
    check('TransferDomain succeeds', isset($r['success']), \json_encode($r));
    check('transfer has privacyProtection and authCode, no years', isset($body['privacyProtection']['level'], $body['privacyProtection']['userConsent']) && $body['authCode'] === 'abc_123_xyz' && !isset($body['years']), \json_encode($body));

    // ── Privacy status reads privacyProtection.level ────────────────────────
    $client = fresh();
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'privacyProtection' => ['contactForm' => true, 'level' => 'high']]);
    check('GetIDProtectStatus reads privacyProtection.level', spaceship_GetIDProtectStatus($base) === 'on');
    $client = fresh();
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'privacyProtection' => ['contactForm' => false, 'level' => 'public']]);
    check('public privacy level is off', spaceship_GetIDProtectStatus($base) === 'off');

    // ── Contact details ─────────────────────────────────────────────────────
    $client = fresh();
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'contacts' => ['registrant' => $contactId]]);
    $client->on('GET', '/contacts/' . $contactId, ['firstName' => 'Jose', 'lastName' => 'Smith', 'email' => 'j@example.com', 'address1' => '1 Main St', 'city' => 'Tokyo', 'country' => 'JP', 'phone' => '+81.312345678']);
    $c = spaceship_GetContactDetails($base);
    check('GetContactDetails tolerates missing optional fields', isset($c['Registrant']) && $c['Registrant']['State'] === '' && $c['Registrant']['Postcode'] === '' && !isset($c['Admin']), \json_encode($c));

    $client = fresh();
    $client->on('PUT', '/contacts', ['contactId' => $contactId]);
    $client->on('PUT', '/domains/example.com/contacts', ['verificationStatus' => null]);
    $details = ['First Name' => 'Ann', 'Last Name' => 'Lee', 'Organization Name' => '', 'Email Address' => 'ann@example.com', 'Address 1' => '1 Main St', 'Address 2' => '', 'City' => 'Ottawa', 'State' => 'Ontario', 'Postcode' => 'K1A 0B1', 'Country' => 'CA', 'Phone Number' => '+1.6135550100'];
    $r = spaceship_SaveContactDetails($base + ['contactdetails' => ['Registrant' => $details, 'Admin' => $details, 'Tech' => $details, 'Billing' => $details]]);
    $put = $client->sent('PUT', '/contacts');
    check('SaveContactDetails uses PUT /contacts', isset($r['success']) && \count($put) === 1 && \count($client->sent('POST', '/contacts')) === 0, \json_encode($r));
    check('SaveContactDetails keeps letters in postcode', ($put[0]['params']['postalCode'] ?? '') === 'K1A 0B1');
    $assign = $client->sent('PUT', '/domains/example.com/contacts');
    check('domain contacts assigned', ($assign[0]['params'] ?? null) === ['registrant' => $contactId, 'admin' => $contactId, 'tech' => $contactId, 'billing' => $contactId]);

    // ── DNS ─────────────────────────────────────────────────────────────────
    $zone = ['items' => [
        ['type' => 'A', 'name' => '@', 'address' => '192.0.2.1', 'ttl' => 3600, 'group' => ['type' => 'custom']],
        ['type' => 'MX', 'name' => '@', 'exchange' => 'mail.example.com', 'preference' => 10, 'ttl' => 3600, 'group' => ['type' => 'custom']],
        ['type' => 'CNAME', 'name' => 'www', 'cname' => 'example.com', 'ttl' => 3600, 'group' => ['type' => 'custom']],
        ['type' => 'TXT', 'name' => '@', 'value' => 'v=spf1 -all', 'ttl' => 3600, 'group' => ['type' => 'custom']],
        ['type' => 'SRV', 'name' => '_sip._tcp', 'service' => '_sip', 'protocol' => '_tcp', 'priority' => 1, 'weight' => 1, 'port' => 5060, 'target' => 'sip.example.com', 'ttl' => 3600, 'group' => ['type' => 'custom']],
        ['type' => 'A', 'name' => 'shop', 'address' => '192.0.2.9', 'ttl' => 3600, 'group' => ['type' => 'product']],
    ], 'total' => 6];
    $client = fresh();
    $client->on('GET', '/dns/records/example.com', $zone);
    $records = spaceship_GetDNS($base);
    $byType = [];
    foreach ($records as $rec) {
        $byType[$rec['type']] = $rec;
    }
    check('GetDNS reads MX exchange and preference', isset($byType['MX']) && $byType['MX']['address'] === 'mail.example.com' && $byType['MX']['priority'] === '10');
    check('GetDNS reads CNAME and TXT values', ($byType['CNAME']['address'] ?? '') === 'example.com' && ($byType['TXT']['address'] ?? '') === 'v=spf1 -all');
    check('GetDNS hides SRV and product records', \count($records) === 4 && !isset($byType['SRV']), \json_encode($records));

    $client = fresh();
    $client->on('GET', '/dns/records/example.com', $zone);
    $client->on('PUT', '/dns/records/example.com', null, 204);
    $client->on('DELETE', '/dns/records/example.com', null, 204);
    $r = spaceship_SaveDNS($base + ['dnsrecords' => [
        ['hostname' => '@', 'type' => 'A', 'address' => '192.0.2.1', 'priority' => ''],
        ['hostname' => '', 'type' => 'MX', 'address' => 'mail.example.com', 'priority' => '10'],
        ['hostname' => 'www.example.com', 'type' => 'CNAME', 'address' => 'example.com', 'priority' => ''],
        ['hostname' => 'blog', 'type' => 'A', 'address' => '192.0.2.5', 'priority' => ''],
        ['hostname' => '', 'type' => 'A', 'address' => '', 'priority' => ''],
    ]]);
    $order = \array_map(function ($q) {
        return $q['method'];
    }, $client->requests);
    $put = $client->sent('PUT', '/dns/records/example.com');
    $del = $client->sent('DELETE', '/dns/records/example.com');
    check('SaveDNS succeeds', isset($r['success']), \json_encode($r));
    check('SaveDNS adds only the new record, with force', \count($put) === 1 && $put[0]['params'] === ['force' => true, 'items' => [['type' => 'A', 'name' => 'blog', 'ttl' => 3600, 'address' => '192.0.2.5']]], \json_encode($put));
    check('SaveDNS deletes only the removed TXT record', \count($del) === 1 && $del[0]['params'] === [['type' => 'TXT', 'name' => '@', 'value' => 'v=spf1 -all']], \json_encode($del));
    check('SaveDNS saves before deleting', $order === ['GET', 'PUT', 'DELETE'], \implode(',', $order));

    // Editing a CNAME: new one saved with force, then the old one deleted
    $client = fresh();
    $client->on('GET', '/dns/records/example.com', ['items' => [
        ['type' => 'CNAME', 'name' => 'www', 'cname' => 'old.example.net', 'ttl' => 3600, 'group' => ['type' => 'custom']],
    ], 'total' => 1]);
    $client->on('PUT', '/dns/records/example.com', null, 204);
    $client->on('DELETE', '/dns/records/example.com', null, 204);
    spaceship_SaveDNS($base + ['dnsrecords' => [['hostname' => 'www', 'type' => 'CNAME', 'address' => 'new.example.net', 'priority' => '']]]);
    $put = $client->sent('PUT', '/dns/records/example.com');
    $del = $client->sent('DELETE', '/dns/records/example.com');
    check('CNAME edit sends the new record with force', ($put[0]['params'] ?? null) === ['force' => true, 'items' => [['type' => 'CNAME', 'name' => 'www', 'ttl' => 3600, 'cname' => 'new.example.net']]], \json_encode($put));
    check('CNAME edit deletes the old record', ($del[0]['params'] ?? null) === [['type' => 'CNAME', 'name' => 'www', 'cname' => 'old.example.net']], \json_encode($del));

    // Pending nameservers A, customer saves B: Sync must not put A back
    $client = fresh();
    \Spaceship\Cache::set('example.com', 'pending_nameservers', ['ns1.old.test', 'ns2.old.test'], 86400);
    $client->on('PUT', '/domains/example.com/nameservers', ['provider' => 'custom', 'hosts' => ['ns1.new.test', 'ns2.new.test']]);
    $r = spaceship_SaveNameservers($base + ['ns1' => 'ns1.new.test', 'ns2' => 'ns2.new.test']);
    check('SaveNameservers succeeds', isset($r['success']), \json_encode($r));
    check('SaveNameservers drops pending nameservers', \Spaceship\Cache::get('example.com', 'pending_nameservers') === null);
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'expirationDate' => '2027-12-22T10:00:00.000Z', 'lifecycleStatus' => 'registered', 'nameservers' => ['provider' => 'custom', 'hosts' => ['ns1.new.test', 'ns2.new.test']]]);
    spaceship_Sync($base);
    $sentHosts = \array_map(function ($q) {
        return $q['params']['hosts'];
    }, $client->sent('PUT', '/domains/example.com/nameservers'));
    check('Sync does not restore the old nameservers', $sentHosts === [['ns1.new.test', 'ns2.new.test']], \json_encode($sentHosts));

    // Error logs mask the API secret and transfer code
    $client = fresh();
    $loggedCalls = [];
    $client->on('PUT', '/contacts', ['contactId' => $contactId]);
    $client->on('POST', '/domains/example.com/transfer', ['detail' => 'Invalid auth code'], 422);
    spaceship_TransferDomain(\array_merge($base, ['APISecret' => 'top-secret-value'], contactParams(['eppcode' => 'EPP-secret-1'])));
    $errorLog = \array_values(\array_filter($loggedCalls, function ($c) {
        return $c['action'] === 'TransferDomain Error';
    }));
    check('error log masks API secret and transfer code', isset($errorLog[0]) && \in_array('top-secret-value', $errorLog[0]['replace'], true) && \in_array('EPP-secret-1', $errorLog[0]['replace'], true), \json_encode($errorLog));

    // ── Nameservers / lock / EPP (unchanged contracts) ──────────────────────
    $client = fresh();
    $client->on('GET', '/domains/example.com', ['name' => 'example.com', 'nameservers' => ['provider' => 'custom', 'hosts' => ['ns1.spaceship.com', 'ns2.spaceship.com']], 'eppStatuses' => ['clientTransferProhibited']]);
    $ns = spaceship_GetNameservers($base);
    check('GetNameservers', ($ns['ns1'] ?? '') === 'ns1.spaceship.com' && ($ns['ns2'] ?? '') === 'ns2.spaceship.com');
    check('GetRegistrarLock from eppStatuses', spaceship_GetRegistrarLock($base) === 'locked');
    $client->on('GET', '/domains/example.com/transfer/auth-code', ['authCode' => 'XyZ-123', 'expires' => '2027-01-01T00:00:00Z']);
    $epp = spaceship_GetEPPCode($base);
    check('GetEPPCode', ($epp['eppcode'] ?? '') === 'XyZ-123');

    echo "\n$passes passed, $failures failed\n";
    exit($failures > 0 ? 1 : 0);
}
