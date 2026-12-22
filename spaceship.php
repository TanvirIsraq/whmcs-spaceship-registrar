<?php

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/lib/Spaceship/ApiClient.php';
require_once __DIR__ . '/lib/Spaceship/Cache.php';

// Load JobFew Framework (Global Addon Helper), or local Premium/ copy as fallback
$_jfBridgeGlobal = defined('ROOTDIR') ? ROOTDIR . '/modules/addons/jobfew_helper/lib/JobFew/Premium/Bridge.php' : '';
$_jfBridgeLocal = __DIR__ . '/lib/Spaceship/Premium/Bridge.php';

if (!empty($_jfBridgeGlobal) && \file_exists($_jfBridgeGlobal)) {
    require_once $_jfBridgeGlobal;
} elseif (\file_exists($_jfBridgeLocal)) {
    require_once $_jfBridgeLocal;
}
unset($_jfBridgeGlobal, $_jfBridgeLocal);

use Spaceship\ApiClient;
use Spaceship\Cache;
use WHMCS\Database\Capsule;

/**
 * Supported registrar configuration options.
 * 
 * include_balance signals WHMCS to show the account balance on the 
 * configuration page, supported via our custom GetAccountBalance function.
 */
function spaceship_GetRegistrarConfigOptions()
{
    return [
        'include_balance' => true,
    ];
}

/**
 * Define module configuration options.
 *
 * @return array
 */
function spaceship_getConfigArray()
{
    $config = [
        'Description' => [
            'FriendlyName' => ' ',
            'Type' => 'System',
            'Value' => '<div class="alert alert-info" style="margin: 5px 0;">
                <h4 style="margin: 0 0 10px 0;">Spaceship.com Registrar Module v2.2.4{PRO_BADGE}</h4>
                <p style="margin-bottom: 10px;">Automate domain registration and management via the Spaceship Public API.</p>
                <div style="margin: 10px 0;">{STATUS_LINE}</div>
                <hr style="margin: 10px 0;">
                <ul style="margin: 0; padding-left: 20px;">
                    <li><strong>📚 Resources:</strong> <a href="https://github.com/TanvirIsraq/whmcs-spaceship-registrar" target="_blank" class="alert-link">GitHub Docs</a></li>
                    <li>Obtain credentials from the <a href="https://www.spaceship.com/application/api-manager/" target="_blank" class="alert-link">API Manager</a>.</li>
                </ul>
            </div>',
        ],
        'APIKey' => [
            'FriendlyName' => 'API Key',
            'Type' => 'text',
            'Size' => '100',
            'Default' => '',
            'Description' => 'Enter your Spaceship API Key',
        ],
        'APISecret' => [
            'FriendlyName' => 'API Secret',
            'Type' => 'password',
            'Size' => '100',
            'Default' => '',
            'Description' => 'Enter your Spaceship API Secret',
        ],
        'TestMode' => [
            'FriendlyName' => 'Test Mode',
            'Type' => 'yesno',
            'OptionName' => 'sandbox',
            'Description' => 'Has no effect: Spaceship has no public sandbox, so all requests go to the live API.',
        ],
    ];

    // Pro/Free Status Handling (Decoupled to Config)
    $configPath = __DIR__ . '/lib/Spaceship/Premium/Config.php';
    if (\file_exists($configPath)) {
        require_once $configPath;
        if (\class_exists('\Spaceship\Premium\Config')) {
            $config = \Spaceship\Premium\Config::enhanceConfig($config);
        }
    } else {
        // Fallback for Free Version
        $config['Description']['Value'] = \str_replace(
            ['{PRO_BADGE}', '{STATUS_LINE}'],
            ['', '<strong>Free Version:</strong> Upgrade for TLD Pricing Sync. <a href="https://my.topeta.com/checkout/?edd_action=add_to_cart&download_id=424" target="_blank" class="alert-link" style="text-decoration: underline;">Upgrade to Premium (PRO)</a>'],
            $config['Description']['Value']
        );
    }

    return $config;
}

/**
 * Activate the module and initialize the cache table.
 */
function spaceship_activate()
{
    try {
        Cache::init();
        return ['status' => 'success', 'description' => 'Spaceship module activated and cache table initialized.'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Could not create cache table: ' . $e->getMessage()];
    }
}

if (!\function_exists('_spaceship_get_client')) {
    /**
     * Get internal API client instance
     *
     * @param array $params
     * @return ApiClient
     */
    function _spaceship_get_client($params)
    {
        return new ApiClient(
            $params['APIKey'],
            $params['APISecret'],
            ($params['TestMode'] ?? '') === 'on'
        );
    }
}

/**
 * Log a module error without exposing credentials or transfer codes.
 *
 * @param string $action
 * @param array $params
 * @param string $message
 * @return void
 */
function _spaceship_log_error($action, $params, $message)
{
    if (!\function_exists('logModuleCall')) {
        return;
    }
    $secrets = [];
    foreach (['APIKey', 'APISecret', 'eppcode', 'transfersecret'] as $key) {
        if (!empty($params[$key]) && \is_string($params[$key])) {
            $secrets[] = $params[$key];
        }
    }
    \logModuleCall('spaceship', $action, $params, $message, '', $secrets);
}

/**
 * Global cache to prevent multiple contact creation calls in same process.
 */
$spaceshipContactCache = [];

/**
 * Helper to fetch domain info with persistent database caching.
 *
 * @param array $params
 * @param bool $force Force fresh fetch
 * @return array
 */
function _spaceship_get_domain_info($params, $force = false)
{
    $domain = $params['domainname'];

    if (!$force) {
        $cached = Cache::get($domain, 'domain_info');
        if ($cached) {
            return $cached;
        }
    }

    $client = _spaceship_get_client($params);
    $result = $client->request('GET', "/domains/{$domain}", [], 'GetDomainInfo');

    // Cache for 290 seconds (slightly less than 5 mins to be safe)
    Cache::set($domain, 'domain_info', $result, 290);
    return $result;
}

/**
 * Helper to fetch privacy status with persistent database caching.
 *
 * GET /domains/{domain} returns privacyProtection.level: "public" or "high".
 */
function _spaceship_get_privacy_status($params, $force = false)
{
    $domain = $params['domainname'];

    if (!$force) {
        $cached = Cache::get($domain, 'privacy_status');
        if ($cached) {
            return $cached;
        }
    }

    $result = _spaceship_get_domain_info($params, $force);

    $level = isset($result['privacyProtection']['level']) ? \strtolower((string) $result['privacyProtection']['level']) : '';
    $status = ($level === 'high') ? 'on' : 'off';

    Cache::set($domain, 'privacy_status', $status, 290);
    return $status;
}

/**
 * Check the availability of one or more domains.
 *
 * POST /domains/available takes up to 20 domains and answers with
 * domains[]: {domain, result, premiumPricing[]}. result is one of
 * available, taken, invalidDomainName, tldNotSupported, unexpectedError.
 *
 * @param array $params
 * @return \WHMCS\Domains\DomainLookup\ResultsList|array
 */
function spaceship_CheckAvailability($params)
{
    $client = _spaceship_get_client($params);

    // The API expects ASCII (A-label) names
    $searchTerm = !empty($params['isIdnDomain']) && !empty($params['punyCodeSearchTerm'])
        ? $params['punyCodeSearchTerm']
        : $params['searchTerm'];
    $searchTerm = \strtolower(\trim((string) $searchTerm, ". \t\n\r\0\x0B"));

    $domainsToCheck = [];
    if (!empty($params['isOverride'])) {
        $domainsToCheck[] = $searchTerm;
    } else {
        foreach ((array) ($params['tldsToInclude'] ?? []) as $tld) {
            $tld = \strtolower(\trim((string) $tld, ". \t\n\r\0\x0B"));
            if ($tld !== '' && $searchTerm !== '') {
                $domainsToCheck[] = $searchTerm . '.' . $tld;
            }
        }
    }
    $domainsToCheck = \array_values(\array_unique($domainsToCheck));

    try {
        $results = new \WHMCS\Domains\DomainLookup\ResultsList();
        $premiumHandler = null; // resolved once, only when a premium name is found

        foreach (\array_chunk($domainsToCheck, 20) as $chunk) {
            $result = $client->request('POST', '/domains/available', ['domains' => $chunk], 'CheckAvailability');

            foreach ((array) ($result['domains'] ?? []) as $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $name = \strtolower(\trim((string) ($item['domain'] ?? ''), '.'));
                $dotPos = \strpos($name, '.');
                if ($dotPos === false || $dotPos === 0) {
                    continue;
                }

                // Split at the first dot so multi-label endings (co.uk) stay intact
                $searchResult = new \WHMCS\Domains\DomainLookup\SearchResult(\substr($name, 0, $dotPos), '.' . \substr($name, $dotPos + 1));
                $status = _spaceship_map_availability((string) ($item['result'] ?? ''));

                if ($status === \WHMCS\Domains\DomainLookup\SearchResult::STATUS_NOT_REGISTERED) {
                    $premium = _spaceship_premium_prices($item);
                    if ($premium !== null) {
                        // A premium name is offered only with premium pricing (WHMCS premium
                        // domains on and a licensed enhancer); otherwise it must not be sold
                        // at the standard price.
                        $applied = false;
                        if ($premium !== false && !empty($params['premiumEnabled'])) {
                            if ($premiumHandler === null) {
                                $premiumHandler = _spaceship_premium_handler_available($params);
                            }
                            if ($premiumHandler) {
                                $applied = \Spaceship\Premium\SearchEnhancer::processPremiumAvailability($searchResult, $premium, $params);
                            }
                        }
                        if (!$applied) {
                            $status = \WHMCS\Domains\DomainLookup\SearchResult::STATUS_RESERVED;
                        }
                    }
                }

                $searchResult->setStatus($status);
                $results->append($searchResult);
            }
        }

        return $results;
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('CheckAvailability Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Map a Spaceship availability result to a WHMCS SearchResult status.
 *
 * @param string $result
 * @return string
 */
function _spaceship_map_availability($result)
{
    $class = '\WHMCS\Domains\DomainLookup\SearchResult';
    switch ($result) {
        case 'available':
            return \constant($class . '::STATUS_NOT_REGISTERED');
        case 'taken':
            return \constant($class . '::STATUS_REGISTERED');
        case 'tldNotSupported':
            return \defined($class . '::STATUS_TLD_NOT_SUPPORTED')
                ? \constant($class . '::STATUS_TLD_NOT_SUPPORTED')
                : \constant($class . '::STATUS_UNKNOWN');
        default:
            // invalidDomainName, unexpectedError, or a value added later
            return \constant($class . '::STATUS_UNKNOWN');
    }
}

/**
 * Premium prices from an availability item, or null when the name is not premium.
 *
 * premiumPricing is always present; an empty list means a standard-priced name.
 * A non-empty list without a usable register price returns false: the name is
 * premium but cannot be priced, so it must not be sold.
 *
 * @param array $item
 * @return array|false|null ['register' => float, 'renew' => float|null, 'currency' => string],
 *                          false for an unpriceable premium name, null for a standard name
 */
function _spaceship_premium_prices($item)
{
    $prices = [];
    foreach ((array) ($item['premiumPricing'] ?? []) as $price) {
        if (!\is_array($price) || !isset($price['operation'], $price['price'])) {
            continue;
        }
        $prices[(string) $price['operation']] = [
            'price' => (float) $price['price'],
            'currency' => isset($price['currency']) ? (string) $price['currency'] : 'USD',
        ];
    }

    if (empty($item['premiumPricing'])) {
        return null;
    }
    if (!isset($prices['register']) || $prices['register']['price'] <= 0) {
        return false;
    }

    return [
        'register' => $prices['register']['price'],
        'renew' => isset($prices['renew']) && $prices['renew']['price'] > 0 ? $prices['renew']['price'] : null,
        'currency' => $prices['register']['currency'],
    ];
}

/**
 * Whether the licensed premium search enhancer can price premium names.
 *
 * @param array $params
 * @return bool
 */
function _spaceship_premium_handler_available($params)
{
    $configPath = __DIR__ . '/lib/Spaceship/Premium/Config.php';
    $enhancerFile = __DIR__ . '/lib/Spaceship/Premium/SearchEnhancer.php';
    if (!\file_exists($configPath) || !\file_exists($enhancerFile)) {
        return false;
    }

    require_once $configPath;
    if (!\class_exists('\Spaceship\Premium\Config') || !\Spaceship\Premium\Config::isActive($params)) {
        return false;
    }

    require_once $enhancerFile;
    return \class_exists('\Spaceship\Premium\SearchEnhancer');
}

/**
 * Helper to prepare contact data from WHMCS params
 *
 * @param array $params
 * @param string $type registrant, admin, tech, or billing
 * @return array
 */
function _spaceship_prepare_contact_data($params, $type)
{
    // WHMCS uses 'firstname', 'lastname' etc for registrant (no prefix)
    // and 'adminfirstname', 'adminlastname' etc for admin
    $prefix = ($type === 'registrant') ? '' : $type;
    $get = function ($field) use ($params, $prefix) {
        if ($prefix !== '' && isset($params[$prefix . $field]) && $params[$prefix . $field] !== '') {
            return $params[$prefix . $field];
        }
        return isset($params[$field]) ? $params[$field] : '';
    };

    $country = \strtoupper(\trim((string) $get('country')));

    // phonenumberformatted is already +CC.NUMBER; otherwise build it from the calling code
    $phone = (string) $get('phonenumberformatted');
    if (!\preg_match('/^\+\d{1,3}\.\d{4,}$/', \trim($phone))) {
        $phone = _spaceship_format_phone((string) $get('phonenumber'), $country, (string) $get('phonecc'));
    }

    // fullstate is the state name; state may be a code
    $state = (string) $get('fullstate');
    if (\trim($state) === '') {
        $state = _spaceship_state_name((string) $get('state'), $country);
    }

    return _spaceship_build_contact([
        'firstName' => $get('firstname'),
        'lastName' => $get('lastname'),
        'organization' => $get('companyname'),
        'email' => $get('email'),
        'address1' => $get('address1'),
        'address2' => $get('address2'),
        'city' => $get('city'),
        'country' => $country,
        'stateProvince' => $state,
        'postalCode' => $get('postcode'),
        'phone' => $phone,
    ]);
}

/**
 * Clean contact fields so they match the PUT /contacts patterns.
 *
 * Names, city and state allow letters, spaces, apostrophes and hyphens;
 * addresses allow letters, digits and # & ' ( ) . / : ; , - \ ; organization
 * must be ASCII; postal codes allow letters, digits, spaces and hyphens;
 * phone is +CC.NUMBER. Accented letters are converted to plain ASCII.
 * Empty optional fields are left out.
 *
 * @param array $data Raw contact fields (Spaceship names)
 * @return array
 */
function _spaceship_build_contact(array $data)
{
    $nameLike = function ($value, $extra = '') {
        $value = _spaceship_ascii((string) $value);
        $value = \preg_replace('/[^A-Za-z\s\'`' . $extra . '-]+/', ' ', $value);
        return \trim(\preg_replace('/\s+/', ' ', $value), " `");
    };

    $address = function ($value) {
        $value = _spaceship_ascii((string) $value);
        $value = \preg_replace('/[^\d#&\'()\.\/:;A-Za-z\s,\\\\-]+/', ' ', $value);
        return \trim(\preg_replace('/\s+/', ' ', $value));
    };

    $postal = _spaceship_ascii((string) ($data['postalCode'] ?? ''));
    $postal = \preg_replace('/[^\dA-Za-z\s-]+/', '', $postal);
    $postal = \trim(\preg_replace('/\s+/', ' ', $postal));
    $postal = \substr(\strtoupper($postal), 0, 16);

    $organization = \trim(\preg_replace('/[^\x20-\x7E]+/', '', _spaceship_ascii((string) ($data['organization'] ?? ''))));

    $state = $nameLike($data['stateProvince'] ?? '');
    if (!\preg_match('/[A-Za-z]/', $state)) {
        $state = '';
    }

    $clean = [
        'firstName' => $nameLike($data['firstName'] ?? ''),
        'lastName' => $nameLike($data['lastName'] ?? ''),
        'organization' => $organization,
        'email' => \trim((string) ($data['email'] ?? '')),
        'address1' => $address($data['address1'] ?? ''),
        'address2' => $address($data['address2'] ?? ''),
        'city' => $nameLike($data['city'] ?? '', '\.'),
        'country' => \strtoupper(\trim((string) ($data['country'] ?? ''))),
        'stateProvince' => $state,
        'postalCode' => $postal,
        'phone' => \trim((string) ($data['phone'] ?? '')),
    ];

    // Required fields stay even when empty so the API reports what is missing
    $required = ['firstName', 'lastName', 'email', 'address1', 'city', 'country', 'phone'];

    return \array_filter($clean, function ($value, $key) use ($required) {
        return $value !== '' || \in_array($key, $required, true);
    }, ARRAY_FILTER_USE_BOTH);
}

/**
 * Accented Latin letters (UTF-8) and their plain ASCII spelling.
 *
 * @return array
 */
function _spaceship_latin_map()
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $groups = [
        ['"', '“ ”'],
        ["'", '‘ ’ ʼ'],
        ['-', '– —'],
        ['A', 'À Á Â Ã Ä Å Ā Ă Ą Ǎ Ḁ Ạ Ả Ấ Ầ Ẩ Ẫ Ậ Ắ Ằ Ẳ Ẵ Ặ'],
        ['AE', 'Æ'],
        ['B', 'Ḃ Ḅ Ḇ'],
        ['C', 'Ç Ć Ĉ Ċ Č Ḉ'],
        ['D', 'Ď Ḋ Ḍ Ḏ Ḑ Ḓ Đ Ð'],
        ['E', 'È É Ê Ë Ē Ĕ Ė Ę Ě Ḕ Ḗ Ḙ Ḛ Ḝ Ẹ Ẻ Ẽ Ế Ề Ể Ễ Ệ Ə'],
        ['F', 'Ḟ'],
        ['G', 'Ĝ Ğ Ġ Ģ Ḡ'],
        ['H', 'Ĥ Ḣ Ḥ Ḧ Ḩ Ḫ Ħ'],
        ['I', 'Ì Í Î Ï Ĩ Ī Ĭ Į İ Ǐ Ḭ Ḯ Ỉ Ị'],
        ['IJ', 'Ĳ'],
        ['J', 'Ĵ'],
        ['K', 'Ķ Ḱ Ḳ Ḵ'],
        ['L', 'Ĺ Ļ Ľ Ŀ Ḷ Ḹ Ḻ Ḽ Ł'],
        ['M', 'Ḿ Ṁ Ṃ'],
        ['N', 'Ñ Ń Ņ Ň Ṅ Ṇ Ṉ Ṋ Ŋ'],
        ['O', 'Ò Ó Ô Õ Ö Ō Ŏ Ő Ơ Ǒ Ṍ Ṏ Ṑ Ṓ Ọ Ỏ Ố Ồ Ổ Ỗ Ộ Ớ Ờ Ở Ỡ Ợ Ø'],
        ['OE', 'Œ'],
        ['P', 'Ṕ Ṗ'],
        ['R', 'Ŕ Ŗ Ř Ṙ Ṛ Ṝ Ṟ'],
        ['S', 'Ś Ŝ Ş Š Ș Ṡ Ṣ Ṥ Ṧ Ṩ'],
        ['SS', 'ẞ'],
        ['T', 'Ţ Ť Ț Ṫ Ṭ Ṯ Ṱ Ŧ'],
        ['TH', 'Þ'],
        ['U', 'Ù Ú Û Ü Ũ Ū Ŭ Ů Ű Ų Ư Ǔ Ǖ Ǘ Ǚ Ǜ Ṳ Ṵ Ṷ Ṹ Ṻ Ụ Ủ Ứ Ừ Ử Ữ Ự'],
        ['V', 'Ṽ Ṿ'],
        ['W', 'Ŵ Ẁ Ẃ Ẅ Ẇ Ẉ'],
        ['X', 'Ẋ Ẍ'],
        ['Y', 'Ý Ŷ Ÿ Ẏ Ỳ Ỵ Ỷ Ỹ'],
        ['Z', 'Ź Ż Ž Ẑ Ẓ Ẕ'],
        ['a', 'à á â ã ä å ā ă ą ǎ ḁ ẚ ạ ả ấ ầ ẩ ẫ ậ ắ ằ ẳ ẵ ặ'],
        ['ae', 'æ'],
        ['b', 'ḃ ḅ ḇ'],
        ['c', 'ç ć ĉ ċ č ḉ'],
        ['d', 'ď ḋ ḍ ḏ ḑ ḓ đ ð'],
        ['e', 'è é ê ë ē ĕ ė ę ě ḕ ḗ ḙ ḛ ḝ ẹ ẻ ẽ ế ề ể ễ ệ ə'],
        ['f', 'ḟ'],
        ['g', 'ĝ ğ ġ ģ ḡ'],
        ['h', 'ĥ ḣ ḥ ḧ ḩ ḫ ẖ ħ'],
        ['i', 'ì í î ï ĩ ī ĭ į ǐ ḭ ḯ ỉ ị ı'],
        ['ij', 'ĳ'],
        ['j', 'ĵ'],
        ['k', 'ķ ḱ ḳ ḵ'],
        ['l', 'ĺ ļ ľ ŀ ḷ ḹ ḻ ḽ ł'],
        ['m', 'ḿ ṁ ṃ'],
        ['n', 'ñ ń ņ ň ŉ ṅ ṇ ṉ ṋ ŋ'],
        ['o', 'ò ó ô õ ö ō ŏ ő ơ ǒ ṍ ṏ ṑ ṓ ọ ỏ ố ồ ổ ỗ ộ ớ ờ ở ỡ ợ ø'],
        ['oe', 'œ'],
        ['p', 'ṕ ṗ'],
        ['q', 'ĸ'],
        ['r', 'ŕ ŗ ř ṙ ṛ ṝ ṟ'],
        ['s', 'ś ŝ ş š ș ṡ ṣ ṥ ṧ ṩ ẛ ſ'],
        ['ss', 'ß'],
        ['t', 'ţ ť ț ṫ ṭ ṯ ṱ ẗ ŧ'],
        ['th', 'þ'],
        ['u', 'ù ú û ü ũ ū ŭ ů ű ų ư ǔ ǖ ǘ ǚ ǜ ṳ ṵ ṷ ṹ ṻ ụ ủ ứ ừ ử ữ ự'],
        ['v', 'ṽ ṿ'],
        ['w', 'ŵ ẁ ẃ ẅ ẇ ẉ ẘ'],
        ['x', 'ẋ ẍ'],
        ['y', 'ý ÿ ŷ ẏ ẙ ỳ ỵ ỷ ỹ'],
        ['z', 'ź ż ž ẑ ẓ ẕ'],
    ];

    $map = [];
    foreach ($groups as $group) {
        foreach (\explode(' ', $group[1]) as $letter) {
            $map[$letter] = $group[0];
        }
    }

    return $map;
}

/**
 * Convert accented and other non-ASCII letters to plain ASCII where possible.
 *
 * @param string $value
 * @return string
 */
function _spaceship_ascii($value)
{
    $value = \trim((string) $value);
    if ($value === '' || !\preg_match('/[^\x20-\x7E]/', $value)) {
        return $value;
    }

    $converted = false;
    if (\class_exists('Transliterator')) {
        $ascii = \Transliterator::create('Any-Latin; Latin-ASCII');
        $converted = $ascii ? $ascii->transliterate($value) : false;
    }
    if (!\is_string($converted) || $converted === '') {
        // Without the intl extension: iconv drops accented letters on some
        // servers ("José" -> "Jos"), so map the common Latin ones first.
        $value = \strtr($value, _spaceship_latin_map());
        $converted = \function_exists('iconv') ? @\iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : false;
    }

    return (\is_string($converted) && $converted !== '') ? $converted : $value;
}

/**
 * Format a phone number as Spaceship's +CC.NUMBER.
 *
 * @param string $phone As entered (may already be +CC.NUMBER or +CC NUMBER)
 * @param string $country ISO 3166-1 alpha-2 code, used to look up the calling code
 * @param string $callingCode Calling code if WHMCS supplied one
 * @return string
 */
function _spaceship_format_phone($phone, $country = '', $callingCode = '')
{
    $phone = \trim((string) $phone);
    if ($phone === '' || \preg_match('/^\+\d{1,3}\.\d{4,}$/', $phone)) {
        return $phone;
    }

    // "+44.20 7946 0018" -> keep the code, strip the rest
    if (\preg_match('/^\+(\d{1,3})\.(.*)$/', $phone, $m)) {
        return '+' . $m[1] . '.' . \preg_replace('/\D/', '', $m[2]);
    }

    $digits = \preg_replace('/\D/', '', $phone);
    $callingCode = \preg_replace('/\D/', '', (string) $callingCode);

    if ($callingCode === '' && $country !== '' && \class_exists('\WHMCS\Utility\Country')) {
        try {
            $countries = new \WHMCS\Utility\Country();
            $callingCode = \preg_replace('/\D/', '', (string) $countries->getCallingCode($country));
        } catch (\Throwable $e) {
            $callingCode = '';
        }
    }

    if ($callingCode !== '') {
        if ($phone[0] !== '+') {
            // National number: drop the trunk prefix 0 (Italy keeps it)
            $national = \in_array(\strtoupper((string) $country), ['IT', 'SM', 'VA'], true) ? $digits : \ltrim($digits, '0');
            return '+' . $callingCode . '.' . ($national !== '' ? $national : $digits);
        }
        if (\strpos($digits, $callingCode) === 0 && \strlen($digits) > \strlen($callingCode)) {
            return '+' . $callingCode . '.' . \substr($digits, \strlen($callingCode));
        }
        // +CC of another country: the split point is unknown, so leave it for the API to reject
    }

    return '+' . $digits;
}

/**
 * Resolve a WHMCS state code to its name (Spaceship only accepts letters).
 *
 * @param string $state
 * @param string $country
 * @return string
 */
function _spaceship_state_name($state, $country)
{
    $state = \trim((string) $state);
    if ($state === '' || $country === '' || !\class_exists('\WHMCS\Utility\Country')) {
        return $state;
    }

    try {
        $countries = new \WHMCS\Utility\Country();
        $name = $countries->getStateNameFromCode($country, $state);
        if (\is_string($name) && \trim($name) !== '') {
            return \trim($name);
        }
    } catch (\Throwable $e) {
        // keep the value as given
    }

    return $state;
}

/**
 * Helper to save contact and return ID, with basic in-memory deduplication
 *
 * @param ApiClient $client
 * @param array $params
 * @param string $type
 * @return string ContactID
 */
function _spaceship_save_contact($client, $params, $type)
{
    return _spaceship_put_contact($client, _spaceship_prepare_contact_data($params, $type), 'SaveContact');
}

/**
 * Save cleaned contact data with PUT /contacts and return its contact ID.
 *
 * @param ApiClient $client
 * @param array $data Output of _spaceship_build_contact()
 * @param string $action Log label
 * @return string
 * @throws \Exception
 */
function _spaceship_put_contact($client, array $data, $action)
{
    global $spaceshipContactCache;
    if (!\is_array($spaceshipContactCache)) {
        $spaceshipContactCache = [];
    }

    $cacheKey = \md5(\json_encode($data));
    if (isset($spaceshipContactCache[$cacheKey])) {
        return $spaceshipContactCache[$cacheKey];
    }

    $result = $client->request('PUT', '/contacts', $data, $action);
    if (empty($result['contactId'])) {
        throw new \Exception('Spaceship did not return a contact ID.');
    }
    $spaceshipContactCache[$cacheKey] = $result['contactId'];

    return $result['contactId'];
}

/**
 * Get the current account balance from Spaceship.
 *
 * @param array $params
 * @return array
 */
function spaceship_GetAccountBalance($params)
{
    $client = _spaceship_get_client($params);

    try {
        // Fallback: If no direct balance endpoint exists, we try a common metadata endpoint
        // For now, returning a static note since Spaceship API v1 does not have /balance
        return [
            'balance' => 'See Dashboard',
            'currency' => 'USD',
        ];
    } catch (\Exception $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * Register a domain.
 *
 * POST /domains/{domain} takes no nameservers and runs asynchronously
 * (202 + spaceship-async-operationid). The module waits briefly for the
 * operation, then sets the nameservers with PUT /domains/{domain}/nameservers.
 * If registration is still pending, the nameservers are kept and applied by
 * the next Sync or GetNameservers call.
 *
 * @param array $params
 * @return array
 */
function spaceship_RegisterDomain($params)
{
    $client = _spaceship_get_client($params);
    $domain = $params['domainname'];

    try {
        // 1. Prepare Contacts
        $contactIds = [];
        foreach (['registrant', 'admin', 'tech', 'billing'] as $type) {
            $contactIds[$type] = _spaceship_save_contact($client, $params, $type);
        }

        // 2. Register Domain
        $registrationData = [
            'autoRenew' => false,
            'years' => (int) $params['regperiod'],
            'privacyProtection' => [
                'level' => !empty($params['idprotection']) ? 'high' : 'public',
                'userConsent' => true,
            ],
            'contacts' => $contactIds,
        ];

        $client->request('POST', "/domains/{$domain}", $registrationData, 'RegisterDomain');
        $operationId = $client->getLastHeader('spaceship-async-operationid');

        // 3. Wait for the async operation
        $operation = _spaceship_wait_for_operation($client, $operationId);
        if ($operation['status'] === 'failed') {
            return ['error' => 'Spaceship registration failed' . ($operation['message'] !== '' ? ': ' . $operation['message'] : '.')];
        }

        // 4. Nameservers
        $hosts = _spaceship_nameserver_hosts($params);
        if (!empty($hosts)) {
            Cache::set($domain, 'pending_nameservers', $hosts, 30 * 86400);
            if ($operation['status'] === 'success') {
                _spaceship_apply_pending_nameservers($params);
            }
        }

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('RegisterDomain Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Nameserver hosts from WHMCS params (ns1-ns5), or [] when fewer than two are set.
 *
 * @param array $params
 * @return array
 */
function _spaceship_nameserver_hosts($params)
{
    $hosts = [];
    for ($i = 1; $i <= 5; $i++) {
        $host = \strtolower(\trim((string) ($params['ns' . $i] ?? ''), " .\t\n\r\0\x0B"));
        if ($host !== '' && !\in_array($host, $hosts, true)) {
            $hosts[] = $host;
        }
    }

    return \count($hosts) >= 2 ? $hosts : [];
}

/**
 * Apply nameservers saved during registration, once the domain exists.
 *
 * @param array $params
 * @param array|null $domainInfo GET /domains/{domain} result, if already fetched
 * @return bool True if nameservers were applied
 */
function _spaceship_apply_pending_nameservers($params, $domainInfo = null)
{
    $domain = $params['domainname'];
    $hosts = Cache::get($domain, 'pending_nameservers');
    if (empty($hosts) || !\is_array($hosts)) {
        return false;
    }

    if ($domainInfo !== null && isset($domainInfo['lifecycleStatus']) && $domainInfo['lifecycleStatus'] === 'creating') {
        return false;
    }

    try {
        $client = _spaceship_get_client($params);
        $client->request('PUT', "/domains/{$domain}/nameservers", [
            'provider' => 'custom',
            'hosts' => \array_values($hosts),
        ], 'SaveNameservers (after registration)');
        Cache::forget($domain, 'pending_nameservers');
        Cache::forget($domain, 'domain_info');
        return true;
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            \logModuleCall('spaceship', 'Pending Nameservers Error', $hosts, $e->getMessage());
        }
        return false;
    }
}

/**
 * Poll an async operation for a short time.
 *
 * @param ApiClient $client
 * @param string|null $operationId
 * @param int $maxSeconds
 * @return array ['status' => 'success'|'failed'|'pending', 'message' => string]
 */
function _spaceship_wait_for_operation($client, $operationId, $maxSeconds = 20)
{
    if (empty($operationId) || !\preg_match('/^[a-zA-Z0-9]+$/', (string) $operationId)) {
        return ['status' => 'pending', 'message' => ''];
    }

    $waited = 0;
    while (true) {
        try {
            $operation = $client->request('GET', "/async-operations/{$operationId}", [], 'GetAsyncOperation');
        } catch (\Exception $e) {
            return ['status' => 'pending', 'message' => $e->getMessage()];
        }

        $status = isset($operation['status']) ? (string) $operation['status'] : 'pending';
        if ($status === 'success' || $status === 'failed') {
            $message = '';
            if ($status === 'failed' && isset($operation['details'])) {
                $message = \is_string($operation['details']) ? $operation['details'] : \json_encode($operation['details']);
            }
            return ['status' => $status, 'message' => $message];
        }

        if ($waited >= $maxSeconds) {
            return ['status' => 'pending', 'message' => ''];
        }
        if (!\defined('SPACESHIP_NO_SLEEP')) {
            \sleep(2);
        }
        $waited += 2;
    }
}

/**
 * Renew a domain.
 *
 * POST /domains/{domain}/renew requires the current expiration date.
 *
 * @param array $params
 * @return array
 */
function spaceship_RenewDomain($params)
{
    $client = _spaceship_get_client($params);

    try {
        $info = _spaceship_get_domain_info($params, true);
        if (empty($info['expirationDate'])) {
            return ['error' => 'Could not read the current expiration date from Spaceship.'];
        }

        $renewalData = [
            'years' => (int) $params['regperiod'],
            'currentExpirationDate' => $info['expirationDate'],
        ];

        $client->request('POST', "/domains/{$params['domainname']}/renew", $renewalData, 'RenewDomain');
        Cache::clear($params['domainname']);

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('RenewDomain Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Transfer a domain.
 *
 * POST /domains/{domain}/transfer requires privacyProtection and takes no years.
 *
 * @param array $params
 * @return array
 */
function spaceship_TransferDomain($params)
{
    $client = _spaceship_get_client($params);

    try {
        // 1. Prepare Contacts
        $contactIds = [];
        foreach (['registrant', 'admin', 'tech', 'billing'] as $type) {
            $contactIds[$type] = _spaceship_save_contact($client, $params, $type);
        }

        // 2. Request Transfer
        $transferData = [
            'autoRenew' => false,
            'privacyProtection' => [
                'level' => !empty($params['idprotection']) ? 'high' : 'public',
                'userConsent' => true,
            ],
            'contacts' => $contactIds,
        ];
        $authCode = \trim((string) ($params['eppcode'] ?? ''));
        if ($authCode !== '') {
            $transferData['authCode'] = $authCode;
        }

        $client->request('POST', "/domains/{$params['domainname']}/transfer", $transferData, 'TransferDomain');

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('TransferDomain Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Get the nameservers for a domain.
 *
 * @param array $params
 * @return array
 */
function spaceship_GetNameservers($params)
{
    try {
        $result = _spaceship_get_domain_info($params);
        if (_spaceship_apply_pending_nameservers($params, $result)) {
            $result = _spaceship_get_domain_info($params, true);
        }

        $ns = [];
        if (isset($result['nameservers']['hosts']) && \is_array($result['nameservers']['hosts'])) {
            foreach (\array_values($result['nameservers']['hosts']) as $i => $host) {
                $ns['ns' . ($i + 1)] = $host;
            }
        }

        return $ns;
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('GetNameservers Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Save nameservers for a domain.
 *
 * @param array $params
 * @return array
 */
function spaceship_SaveNameservers($params)
{
    $client = _spaceship_get_client($params);

    try {
        $hosts = [
            $params['ns1'],
            $params['ns2'],
        ];

        if (!empty($params['ns3']))
            $hosts[] = $params['ns3'];
        if (!empty($params['ns4']))
            $hosts[] = $params['ns4'];
        if (!empty($params['ns5']))
            $hosts[] = $params['ns5'];

        $nsData = [
            'provider' => 'custom',
            'hosts' => $hosts,
        ];

        $client->request('PUT', "/domains/{$params['domainname']}/nameservers", $nsData, 'SaveNameservers');

        // Clear cache so user sees new NS immediately. Nameservers saved during a
        // pending registration are now out of date and must not be applied later.
        Cache::clear($params['domainname']);
        Cache::forget($params['domainname'], 'pending_nameservers');

        return ['success' => true];
    } catch (\Exception $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * Get registrar lock status.
 *
 * @param array $params
 * @return string lock, unlock
 */
function spaceship_GetRegistrarLock($params)
{
    try {
        /** 
         * Important: The specific /transfer/lock endpoint only supports PUT.
         * We retrieve status from the main domain info object instead.
         */
        $result = _spaceship_get_domain_info($params);

        $isLocked = false;

        // Method 1: direct isLocked boolean field
        if (isset($result['isLocked'])) {
            $isLocked = (bool) $result['isLocked'];
        }

        /**
         * Method 2: Fallback to EPP Statuses. 
         * 'clientTransferProhibited' indicates an active lock at the registry.
         */
        if (!$isLocked && isset($result['eppStatuses']) && is_array($result['eppStatuses'])) {
            if (in_array('clientTransferProhibited', $result['eppStatuses'])) {
                $isLocked = true;
            }
        }

        return $isLocked ? 'locked' : 'unlocked';
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('GetRegistrarLock Error', $params, $e->getMessage());
        }
        /**
         * Return 'unlocked' on error to allow the user to see the 'Enable Lock' button,
         * which serves as a pathway for them to attempt to fix the state.
         */
        return 'unlocked';
    }
}

/**
 * Get the current transfer status of a domain.
 *
 * @param array $params
 * @return array
 */
function spaceship_GetTransferStatus($params)
{
    $client = _spaceship_get_client($params);

    try {
        $result = $client->request('GET', "/domains/{$params['domainname']}/transfer", [], 'GetTransferStatus');

        // Map Spaceship status (pending, completed, failed)
        return [
            'status' => $result['status'],
        ];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('GetTransferStatus Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Update registrar lock status.
 *
 * @param array $params
 * @return array
 */
function spaceship_SaveRegistrarLock($params)
{
    $client = _spaceship_get_client($params);

    // WHMCS sends 'locked' or 'unlocked' in 'lockenabled' field
    $lockEnabled = isset($params['lockenabled']) ? $params['lockenabled'] : '';
    $isLocked = ($lockEnabled === 'locked');

    try {
        $client->request('PUT', "/domains/{$params['domainname']}/transfer/lock", [
            'isLocked' => (bool) $isLocked
        ], 'SaveRegistrarLock');

        // Clear cache
        Cache::clear($params['domainname']);

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('SaveRegistrarLock Error', $params, $e->getMessage());
        }
        return ['error' => 'Failed to update lock status: ' . $e->getMessage()];
    }
}

/**
 * Get ID Protection (WHOIS Privacy) status.
 *
 * @param array $params
 * @return string
 */
function spaceship_GetIDProtectStatus($params)
{
    try {
        return _spaceship_get_privacy_status($params);
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('GetIDProtectStatus Error', $params, $e->getMessage());
        }
        return '';
    }
}

/**
 * Toggle ID Protection (WHOIS Privacy)
 *
 * @param array $params
 * @return array
 */
function spaceship_IDProtectToggle($params)
{
    $client = _spaceship_get_client($params);
    $status = (bool) $params['protectenable'];

    try {
        /**
         * Privacy Update Spec (Verified from docs.spaceship.dev):
         * Endpoint: PUT /v1/domains/{domainName}/privacy/preference
         * Payload: {"privacyLevel": "high"|"public", "userConsent": true}
         */
        $updateData = [
            'privacyLevel' => $status ? 'high' : 'public',
            'userConsent' => true
        ];

        $client->request('PUT', "/domains/{$params['domainname']}/privacy/preference", $updateData, 'IDProtectToggle');

        // Clear cache
        Cache::clear($params['domainname']);

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('IDProtectToggle Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Get domain auth code.
 *
 * @param array $params
 * @return array
 */
function spaceship_GetEPPCode($params)
{
    $client = _spaceship_get_client($params);

    try {
        $result = $client->request('GET', "/domains/{$params['domainname']}/transfer/auth-code", [], 'GetEPPCode');

        return [
            'eppcode' => $result['authCode']
        ];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('GetEPPCode Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Synchronize domain status and expiry.
 * 
 * Uses forceful refresh to bypass the in-memory cache and get live 
 * data from the registrar. Also applies nameservers saved during a
 * registration that was still pending.
 *
 * @param array $params
 * @return array
 */
function spaceship_Sync($params)
{
    try {
        $result = _spaceship_get_domain_info($params, true);
        _spaceship_apply_pending_nameservers($params, $result);

        $expiry = new \DateTime($result['expirationDate']);
        $status = isset($result['lifecycleStatus']) ? $result['lifecycleStatus'] : '';

        /**
         * Status Mapping (lifecycleStatus): creating, registered, grace1, grace2, redemption.
         */
        return [
            'expirydate' => $expiry->format('Y-m-d'),
            'active' => ($status === 'registered'),
            'expired' => (\in_array($status, ['expired', 'grace1', 'grace2', 'redemption'], true)),
            'redemption' => ($status === 'redemption'),
        ];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('Sync Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Get the contact details for a domain.
 *
 * @param array $params
 * @return array
 */
function spaceship_GetContactDetails($params)
{
    $client = _spaceship_get_client($params);
    static $localContactCache = []; // Process-level cache

    try {
        $domainInfo = _spaceship_get_domain_info($params);
        $contacts = [];

        foreach (['registrant', 'admin', 'tech', 'billing'] as $type) {
            if (empty($domainInfo['contacts'][$type])) {
                continue;
            }
            $contactId = $domainInfo['contacts'][$type];

            // Deduplication: If we already fetched this ID in this call or a previous one in same process
            if (!isset($localContactCache[$contactId])) {
                $localContactCache[$contactId] = $client->request('GET', "/contacts/{$contactId}", [], 'GetContactDetails');
            }

            $details = (array) $localContactCache[$contactId];
            $field = function ($key) use ($details) {
                return isset($details[$key]) ? (string) $details[$key] : '';
            };
            $contacts[\ucfirst($type)] = [
                'First Name' => $field('firstName'),
                'Last Name' => $field('lastName'),
                'Organization Name' => $field('organization'),
                'Email Address' => $field('email'),
                'Address 1' => $field('address1'),
                'Address 2' => $field('address2'),
                'City' => $field('city'),
                'State' => $field('stateProvince'),
                'Postcode' => $field('postalCode'),
                'Country' => $field('country'),
                'Phone Number' => $field('phone'),
            ];
        }

        return $contacts;
    } catch (\Exception $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * Save contact details for a domain.
 *
 * Each contact is saved with PUT /contacts (the only documented method),
 * then assigned with PUT /domains/{domain}/contacts.
 *
 * @param array $params
 * @return array
 */
function spaceship_SaveContactDetails($params)
{
    $client = _spaceship_get_client($params);

    try {
        $contactIds = [];

        foreach (['Registrant', 'Admin', 'Tech', 'Billing'] as $type) {
            if (empty($params['contactdetails'][$type]) || !\is_array($params['contactdetails'][$type])) {
                continue;
            }
            $details = $params['contactdetails'][$type];
            $value = function ($key) use ($details) {
                return isset($details[$key]) ? (string) $details[$key] : '';
            };

            $country = \strtoupper(\trim($value('Country')));
            $contactData = _spaceship_build_contact([
                'firstName' => $value('First Name'),
                'lastName' => $value('Last Name'),
                'organization' => $value('Organization Name'),
                'email' => $value('Email Address'),
                'address1' => $value('Address 1'),
                'address2' => $value('Address 2'),
                'city' => $value('City'),
                'country' => $country,
                'stateProvince' => _spaceship_state_name($value('State'), $country),
                'postalCode' => $value('Postcode'),
                'phone' => _spaceship_format_phone($value('Phone Number'), $country),
            ]);

            $contactIds[\strtolower($type)] = _spaceship_put_contact($client, $contactData, 'SaveContactDetails');
        }

        if (empty($contactIds['registrant'])) {
            return ['error' => 'Registrant contact details are required.'];
        }

        $client->request('PUT', "/domains/{$params['domainname']}/contacts", $contactIds, 'UpdateDomainContacts');

        // Clear cache
        Cache::clear($params['domainname']);

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('SaveContactDetails Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Record types the WHMCS DNS form edits, and the Spaceship field holding each value.
 * Other types (SRV, CAA, NS, ...) are never shown and never changed.
 *
 * @return array
 */
function _spaceship_dns_type_map()
{
    return [
        'A' => ['value' => 'address', 'priority' => null],
        'AAAA' => ['value' => 'address', 'priority' => null],
        'CNAME' => ['value' => 'cname', 'priority' => null],
        'MX' => ['value' => 'exchange', 'priority' => 'preference'],
        'TXT' => ['value' => 'value', 'priority' => null],
    ];
}

/**
 * Fetch all DNS records of a domain (GET /dns/records/{domain} is paginated).
 *
 * @param ApiClient $client
 * @param string $domain
 * @return array Raw Spaceship records
 */
function _spaceship_fetch_dns_records($client, $domain)
{
    $items = [];
    $take = 100;
    $skip = 0;
    do {
        $result = $client->request('GET', "/dns/records/{$domain}", ['take' => $take, 'skip' => $skip], 'GetDNS');
        $page = isset($result['items']) && \is_array($result['items']) ? $result['items'] : [];
        $items = \array_merge($items, $page);
        $skip += $take;
        $total = isset($result['total']) ? (int) $result['total'] : 0;
    } while (\count($page) === $take && $skip < $total);

    return $items;
}

/**
 * Convert a raw Spaceship record to a WHMCS record, or null if WHMCS can't edit it.
 *
 * Only records of the "custom" group are editable; product, personal
 * nameserver and other system records are left alone.
 *
 * @param array $item
 * @return array|null
 */
function _spaceship_dns_item_to_record($item)
{
    $map = _spaceship_dns_type_map();
    $type = \strtoupper((string) ($item['type'] ?? ''));
    if (!isset($map[$type])) {
        return null;
    }
    if (isset($item['group']['type']) && $item['group']['type'] !== 'custom') {
        return null;
    }

    return [
        'hostname' => (string) ($item['name'] ?? '@'),
        'type' => $type,
        'address' => (string) ($item[$map[$type]['value']] ?? ''),
        'priority' => $map[$type]['priority'] ? (string) ($item[$map[$type]['priority']] ?? '') : '',
    ];
}

/**
 * Comparison key for a WHMCS-format record (TXT values are case-sensitive).
 *
 * @param array $record
 * @return string
 */
function _spaceship_dns_record_key($record)
{
    $type = \strtoupper($record['type']);
    $address = \trim((string) $record['address']);
    if ($type !== 'TXT') {
        $address = \strtolower(\rtrim($address, '.'));
    }
    $hostname = \strtolower(\trim((string) $record['hostname']));

    return \implode('|', [$type, $hostname === '' ? '@' : $hostname, $address, \trim((string) $record['priority'])]);
}

/**
 * Get DNS records for a domain.
 *
 * @param array $params
 * @return array
 */
function spaceship_GetDNS($params)
{
    $client = _spaceship_get_client($params);

    try {
        $records = [];
        foreach (_spaceship_fetch_dns_records($client, $params['domainname']) as $item) {
            $record = \is_array($item) ? _spaceship_dns_item_to_record($item) : null;
            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    } catch (\Exception $e) {
        $message = $e->getMessage();

        // Friendly translation for common DNS setup issues
        if (\strpos($message, '404') !== false) {
            $message = "DNS records not found. This domain might not be using Spaceship nameservers.";
        }

        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('GetDNS Error', $params, $e->getMessage());
        }
        return ['error' => $message];
    }
}

/**
 * Save DNS records for a domain.
 *
 * PUT /dns/records/{domain} only adds records (or updates TTL); it does not
 * replace the zone. So new records are saved first (with force, as the old
 * version of an edited record still exists), then records removed in
 * WHMCS are deleted with DELETE /dns/records/{domain}. Only editable custom
 * records (A, AAAA, CNAME, MX, TXT) are ever deleted.
 *
 * @param array $params
 * @return array
 */
function spaceship_SaveDNS($params)
{
    $client = _spaceship_get_client($params);
    $domain = $params['domainname'];
    $map = _spaceship_dns_type_map();

    try {
        // Current editable records, keyed
        $existing = [];
        foreach (_spaceship_fetch_dns_records($client, $domain) as $item) {
            $record = \is_array($item) ? _spaceship_dns_item_to_record($item) : null;
            if ($record !== null) {
                $existing[_spaceship_dns_record_key($record)] = $item;
            }
        }

        // Submitted records, keyed
        $wanted = [];
        foreach ((array) ($params['dnsrecords'] ?? []) as $record) {
            if (!\is_array($record)) {
                continue;
            }
            $type = \strtoupper(\trim((string) ($record['type'] ?? '')));
            $address = \trim((string) ($record['address'] ?? ''));
            if ($address === '' || !isset($map[$type])) {
                continue; // blank row or a type Spaceship can't take from this form
            }

            $hostname = \trim((string) ($record['hostname'] ?? ''));
            $suffix = '.' . \strtolower($domain);
            if (\strtolower(\rtrim($hostname, '.')) === \strtolower($domain)) {
                $hostname = '@';
            } elseif (\substr(\strtolower(\rtrim($hostname, '.')), -\strlen($suffix)) === $suffix) {
                $hostname = \substr(\rtrim($hostname, '.'), 0, -\strlen($suffix));
            }
            if ($hostname === '') {
                $hostname = '@';
            }

            $priority = '';
            if ($map[$type]['priority']) {
                $priority = \trim((string) ($record['priority'] ?? ''));
                if ($priority === '' || $priority === 'N/A') {
                    $priority = '10';
                }
                $priority = (string) (int) $priority;
            }

            $clean = ['hostname' => $hostname, 'type' => $type, 'address' => $address, 'priority' => $priority];
            $wanted[_spaceship_dns_record_key($clean)] = $clean;
        }

        // Save new records first, so a failed save deletes nothing
        $toSave = [];
        foreach ($wanted as $key => $record) {
            if (isset($existing[$key])) {
                continue;
            }
            $item = [
                'type' => $record['type'],
                'name' => $record['hostname'],
                'ttl' => 3600,
                $map[$record['type']]['value'] => $record['address'],
            ];
            if ($map[$record['type']]['priority']) {
                $item[$map[$record['type']]['priority']] = (int) $record['priority'];
            }
            $toSave[] = $item;
        }

        if (!empty($toSave)) {
            // force: the old record still exists at this point (it is deleted below), so
            // changing a CNAME, or switching a name between A and CNAME, would otherwise conflict
            $client->request('PUT', "/dns/records/{$domain}", ['force' => true, 'items' => $toSave], 'SaveDNS');
        }

        $toDelete = [];
        foreach ($existing as $key => $item) {
            if (!isset($wanted[$key])) {
                unset($item['ttl'], $item['group']);
                $toDelete[] = $item;
            }
        }

        if (!empty($toDelete)) {
            $client->request('DELETE', "/dns/records/{$domain}", $toDelete, 'DeleteDNS');
        }

        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('SaveDNS Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Register a personal nameserver (Child Nameserver).
 *
 * @param array $params
 * @return array
 */
function spaceship_RegisterNameserver($params)
{
    $client = _spaceship_get_client($params);

    /**
     * Formatting Note:
     * WHMCS sends the full nameserver (ns1.example.com).
     * Spaceship API expects only the host prefix (ns1).
     */
    $host = \str_replace('.' . $params['domainname'], '', $params['nameserver']);

    try {
        // Spaceship API uses PUT with a host-specific path and "ips" array.
        $ips = [];
        if (!empty($params['ipaddress'])) {
            $ips[] = $params['ipaddress'];
        }

        $client->request('PUT', "/domains/{$params['domainname']}/personal-nameservers/{$host}", [
            'host' => $host,
            'ips' => $ips,
        ], 'RegisterNameserver');
        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('RegisterNameserver Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Modify a personal nameserver (Child Nameserver).
 *
 * @param array $params
 * @return array
 */
function spaceship_ModifyNameserver($params)
{
    $client = _spaceship_get_client($params);
    $host = \str_replace('.' . $params['domainname'], '', $params['nameserver']);

    try {
        // Update the host configuration with the new IP(s).
        $ips = [];
        if (!empty($params['newipaddress'])) {
            $ips[] = $params['newipaddress'];
        } elseif (!empty($params['currentipaddress'])) {
            $ips[] = $params['currentipaddress'];
        }

        $client->request('PUT', "/domains/{$params['domainname']}/personal-nameservers/{$host}", [
            'host' => $host,
            'ips' => $ips,
        ], 'ModifyNameserver');
        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('ModifyNameserver Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Delete a personal nameserver (Child Nameserver).
 *
 * @param array $params
 * @return array
 */
function spaceship_DeleteNameserver($params)
{
    $client = _spaceship_get_client($params);
    $host = \str_replace('.' . $params['domainname'], '', $params['nameserver']);

    try {
        $client->request('DELETE', "/domains/{$params['domainname']}/personal-nameservers/{$host}", [], 'DeleteNameserver');
        return ['success' => true];
    } catch (\Exception $e) {
        if (\function_exists('logModuleCall')) {
            _spaceship_log_error('DeleteNameserver Error', $params, $e->getMessage());
        }
        return ['error' => $e->getMessage()];
    }
}



/**
 * Get TLD pricing synchronization (Premium Feature).
 * Returns a ResultsList of ImportItem objects as required by WHMCS.
 *
 * @param array $params
 * @return \WHMCS\Results\ResultsList
 */
function spaceship_GetTldPricing($params)
{
    try {
        $resultsClass = '\WHMCS\Domains\TldSync\ResultsList';
        if (!\class_exists($resultsClass)) {
            $resultsClass = '\WHMCS\Results\ResultsList';
        }
        $results = \class_exists($resultsClass) ? new $resultsClass() : [];

        // Check for premium activation (decoupled to Config class)
        $configPath = __DIR__ . '/lib/Spaceship/Premium/Config.php';
        if (\file_exists($configPath)) {
            require_once $configPath;
            if (\class_exists('\Spaceship\Premium\Config') && \Spaceship\Premium\Config::isActive($params)) {
                // Feature Toggle Check: Only block background Cron (CLI) if disabled.
                // Manual Sync (Web) is always allowed if the license is active.
                if (($params['EnableAutoSync'] ?? '') !== 'on' && \PHP_SAPI === 'cli') {
                    if (\function_exists('logModuleCall')) {
                        \logModuleCall('spaceship', 'Sync: Skipped', 'Auto-Sync Disabled', 'TLD Pricing Sync is disabled for automated cron tasks.');
                    }
                    return $results;
                }

                $syncFile = __DIR__ . '/lib/Spaceship/Premium/PricingSync.php';
                if (\file_exists($syncFile)) {
                    require_once $syncFile;
                    if (class_exists('\Spaceship\Premium\PricingSync')) {
                        return (new \Spaceship\Premium\PricingSync($params))->handle();
                    } else {
                        if (\function_exists('logModuleCall')) {
                            \logModuleCall('spaceship', 'Sync: Error', 'Class Missing', 'PricingSync class not found in file.');
                        }
                    }
                } else {
                    if (\function_exists('logModuleCall')) {
                        \logModuleCall('spaceship', 'Sync: Error', 'File Missing', 'PricingSync file missing at ' . $syncFile);
                    }
                }
            }
        }

        return $results;
    } catch (\Throwable $e) {
        if (\function_exists('logModuleCall')) {
            \logModuleCall('spaceship', 'Sync: FATAL ERROR', $e->getMessage(), $e->getTraceAsString());
        }
        return new \WHMCS\Results\ResultsList();
    }
}



