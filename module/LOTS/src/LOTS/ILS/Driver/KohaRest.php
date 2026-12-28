<?php

namespace LOTS\ILS\Driver;
use VuFind\Exception\ILS as ILSException;
/*use VuFind\View\Helper\Root\SafeMoneyFormat;*/
use VuFind\Service\CurrencyFormatter;


class KohaRest extends \VuFind\ILS\Driver\KohaRest
{
    protected $lotsConfig;

    /**
     * Branches fetched from Koha during this request (see getAvailableBranches).
     *
     * @var array|null
     */
    protected $availableBranches = null;

    /**
     * Answers to GET requests already made during this page load (see makeRequest).
     *
     * @var array
     */
    protected $requestMemo = [];

    /**
     * Override item status mappings to add On Order support.
     * Item::NotForLoan with status -1 means the item is on order in Koha.
     * SUPVARM-277 / LOTS-87
     *
     * @var array
     */
    protected $itemStatusMappings = [
        'Item::Held'         => 'On Hold',
        'Item::Waiting'      => 'On Holdshelf',
        'Item::NotForLoan-1' => 'On Order',
        'Item::CheckedOut'   => 'Checked Out', // LotsLerum-160: shows as "Utlånad" (sv.ini)
    ];

    public function __construct(
        \VuFind\Date\Converter $dateConverter,
        $sessionFactory,
        ?CurrencyFormatter $currencyFormatter
    ) {
        parent::__construct($dateConverter, $sessionFactory, $currencyFormatter);
    }

    public function setLotsConfig($lotsConfig)
    {
        $this->lotsConfig = $lotsConfig;
    }

    /* vufind v 11 fix*/
    protected $userService = null;

    public function setUserService(\VuFind\Db\Service\UserServiceInterface $userService)
    {
      $this->userService = $userService;
    }
    /* /vufind v 11 fix*/

    /** Added for LOTS to set history. LOBININTEG-19
      * Update Patron Transaction History State
      *
      * Enable or disable patron's transaction history
      *
      * @param array $patron The patron array from patronLogin
      * @param mixed $state  Any of the configured values
      *
      * @return array Associative array of the results
      */
    public function updateTransactionHistoryState($patron, $state)
    {
        return $this->updatePatron($patron, ['privacy' => (int)$state]);
    }

    /**
     * Update patron's Mobile alert number
     *
     * @param array  $patron Patron array
     * @param string $number Mobile alert number
     *
     * @throws ILSException
     *
     * @return array Associative array of the results
     */
    public function updateMobileNumber($patron, $number)
    {
        $fields = !empty($this->config['updateMobileNumber']['fields'])
            ? explode(',', $this->config['updateMobileNumber']['fields'])
            : ['mobile_number'];

        $update = [];
        foreach ($fields as $field) {
            $update[$field] = $number;
        }

        return $this->updatePatron($patron, $update);
    }

    /**
     * Update patron's phone number
     *
     * @param array  $patron Patron array
     * @param string $phone  Phone number
     *
     * @throws ILSException
     *
     * @return array Associative array of the results
     */
    public function updatePhone($patron, $phone)
    {
        return $this->updatePatron($patron, ['phone' => $phone]);
    }

    /**
     * Update patron's SMS alert number
     *
     * @param array  $patron Patron array
     * @param string $number SMS alert number
     *
     * @throws ILSException
     *
     * @return array Associative array of the results
     */
    public function updateSmsNumber($patron, $number)
    {
        $fields = !empty($this->config['updateSmsNumber']['fields'])
            ? explode(',', $this->config['updateSmsNumber']['fields'])
            : ['sms_number'];

        $update = [];
        foreach ($fields as $field) {
            $update[$field] = $number;
        }

        return $this->updatePatron($patron, $update);
    }

    /**
     * Get Patron Profile
     *
     * This is responsible for retrieving the profile for a specific patron.
     *
     * @param array $patron The patron array
     *
     * @throws ILSException
     * @return array        Array of the patron's profile data on success.
     */
    public function getMyProfile($patron)
    {
        $result = $this->makeRequest(['v1', 'patrons', $patron['id']]);

        if (200 !== $result['code']) {
            throw new ILSException('Problem with Koha REST API.');
        }

        $result = $result['data'];
        return [
            'patron_id' => $result["patron_id"],
            'cardnumber' => $result['cardnumber'],
            'firstname' => $result['firstname'],
            'lastname' => $result['surname'],
            'phone' => $result['phone'],
            'mobile_phone' => $result['mobile'],
            'sms_number' => $result['sms_number'],
            'email' => $result['email'],
            'address1' => $result['address'],
            'address2' => $result['address2'],
            'zip' => $result['postal_code'],
            'city' => $result['city'],
            'country' => $result['country'],
            'loan_history' => $result['privacy'],
            'expiration_date' => $this->convertDate($result['expiry_date'] ?? null)
        ];
    }

    /**
     * Update a patron in Koha with the data in $fields
     *
     * @param array $patron The patron array from patronLogin
     * @param array $fields Patron fields to update
     *
     * @return array ILS driver response
     */
    protected function updatePatron($patron, $fields)
    {
        $result = $this->makeRequest(['v1', 'patrons', $patron['id']]);

        $request = $result['data'];
        // Unset read-only fields
        unset($request['anonymized']);
        unset($request['restricted']);
        unset($request['expired']);
        unset($request['self_renewal_available']);

        $request = array_merge($request, $fields);

        $result = $this->makeRequest(
            [
                'path' => ['v1', 'patrons', $patron['id']],
                'json' => $request,
                'method' => 'PUT',
                'errors' => true
            ]
        );
        if ($result['code'] >= 300) {
            return [
                'success' => false,
                'status' => 'Updating of patron information failed',
                'sys_message' => $result['data']['error'] ?? $result['code']
            ];
        }

        return [
            'success' => true,
            'status' => 202 === $result['code']
                ? 'request_change_done' : 'request_change_accepted',
            'sys_message' => ''
        ];
    }
    /**
     * Helper function for formatting currency
     *
     * @param $amount Number to format
     *
     * @return string
     */
    protected function formatMoney($amount)
    {
        $byPass = $this->lotsConfig->General->byPassSafeMoneyFormat;
        # LOTS  SafeMoney does not work
        if (isset($byPass) && $byPass == "1") {
            return $amount;
        } elseif (null === $this->safeMoneyFormat) {
            throw new \Exception('SafeMoneyFormat helper not available');
        }
        return ($this->safeMoneyFormat)($amount);
    }


    public function updateHolds(
        array $holdsDetails,
        array $fields,
        array $patron
    ): array {
        $results = [];
        foreach ($holdsDetails as $requestId) {
            $updateFields = [];
            // Suspension (bool) has its own endpoint, so we need to distinguish
            // between the cases
            if (isset($fields['frozen'])) {
                if ($fields['frozen']) {
                    if (isset($fields['frozenThrough'])) {
                        $updateFields['suspended_until']
                        
                        = date('c', $fields['frozenThroughTS'] + 86399); //(rfc3339) else KOHA give internal error
                        #= date('Y-m-d', $fields['frozenThroughTS']) . ' 23:59:59';
                        $result = false;
                    } else {
                        $result = $this->makeRequest(
                            [
                                'path' => ['v1', 'holds', $requestId, 'suspension'],
                                'method' => 'POST',
                                'errors' => true
                            ],
                            true
                        );
                        $results[$requestId]['success'] = empty($results[$requestId]['status']);
                    }
                } else {
                    $result = $this->makeRequest(
                        [
                            'path' => ['v1', 'holds', $requestId, 'suspension'],
                            'method' => 'DELETE',
                            'errors' => true
                        ]
                    );
                }
                if ($result && $result['code'] >= 300) {
                    $results[$requestId]['status']
                        = $result['data']['error'] ?? 'hold_error_update_failed';
                }
            }
            if (empty($results[$requestId]['errors'])) {
                if (isset($fields['pickUpLocation'])) {
                    $updateFields['pickup_library_id'] = $fields['pickUpLocation'];
                }
                if ($updateFields) {
                    $result = $this->makeRequest(
                        [
                            'path' => ['v1', 'holds', $requestId],
                            'method' => 'PUT',
                            'json' => $updateFields,
                            'errors' => true
                        ]
                    );
                    if ($result['code'] >= 300) {
                        $results[$requestId]['status']
                            = $result['data']['error'] ?? 'hold_error_update_failed';
                    }
                }
            }

            $results[$requestId]['success'] = empty($results[$requestId]['status']);
        }

        return $results;
    }    

    protected function makeRequest($request, $dojson = false)
    {
        // Set up the request
        $apiUrl = $this->config['Catalog']['host'] . '/';

        // Handle the simple case of just a path in $request
        if (is_string($request) || !isset($request['path'])) {
            $request = [
                'path' => $request
            ];
        }

        // Identical GET requests within one page load are sent to Koha only once
        $isGet = 'GET' === ($request['method'] ?? 'GET');
        $memoKey = $isGet ? md5(json_encode([$request, $dojson])) : null;
        if (null !== $memoKey && isset($this->requestMemo[$memoKey])) {
            return $this->requestMemo[$memoKey];
        }
        if (!$isGet) {
            $this->requestMemo = [];
        }

        if (is_array($request['path'])) {
            $apiUrl .= implode('/', array_map('urlencode', $request['path']));
        } else {
            $apiUrl .= $request['path'];
        }

        $client = $this->createHttpClient($apiUrl);
        $client->getRequest()->getHeaders()
            ->addHeaderLine('Authorization', $this->getOAuth2Token());

        if ($dojson) {
            $client->getRequest()->getHeaders()
                ->addHeaderLine(
                    'Content-Type',
                    'application/json'
                );
        }

        // Add params
        if (!empty($request['query'])) {
            $client->setParameterGet($request['query']);
        }
        if (!empty($request['form'])) {
            $client->setParameterPost($request['form']);
        } elseif (!empty($request['json'])) {
            $client->getRequest()->setContent(json_encode($request['json']));
            $client->getRequest()->getHeaders()->addHeaderLine(
                'Content-Type',
                'application/json'
            );
        }

        if (!empty($request['headers'])) {
            $requestHeaders = $client->getRequest()->getHeaders();
            foreach ($request['headers'] as $name => $value) {
                $requestHeaders->addHeaderLine($name, [$value]);
            }
        }

        // Send request and retrieve response
        $method = $request['method'] ?? 'GET';
        $startTime = microtime(true);
        $client->setMethod($method);

        try {
            $response = $client->send();
        } catch (\Exception $e) {
            $this->logError(
                "$method request for '$apiUrl' failed: " . $e->getMessage()
            );
            throw new ILSException('Problem with Koha REST API.');
        }

        // If we get a 401, we need to renew the access token and try again
        if ($response->getStatusCode() == 401) {
            $client->getRequest()->getHeaders()
                ->addHeaderLine('Authorization', $this->getOAuth2Token(true));

            try {
                $response = $client->send();
            } catch (\Exception $e) {
                $this->logError(
                    "$method request for '$apiUrl' failed: " . $e->getMessage()
                );
                throw new ILSException('Problem with Koha REST API.');
            }
        }

        $result = $response->getBody();

        $fullUrl = $apiUrl;
        if ($method == 'GET') {
            $fullUrl .= '?' . $client->getRequest()->getQuery()->toString();
        }
        $this->debug(
            '[' . round(microtime(true) - $startTime, 4) . 's]'
            . " $method request $fullUrl" . PHP_EOL . 'response: ' . PHP_EOL
            . $result
        );

        // Handle errors as complete failures only if the API call didn't return
        // valid JSON that the caller can handle
        $decodedResult = json_decode($result, true);
        if (empty($request['errors']) && !$response->isSuccess()
            && (null === $decodedResult || !empty($decodedResult['error'])
            || !empty($decodedResult['errors']))
        ) {
            $params = $method == 'GET'
                ? $client->getRequest()->getQuery()->toString()
                : $client->getRequest()->getPost()->toString();
            $this->logError(
                "$method request for '$apiUrl' with params '$params' and contents '"
                . $client->getRequest()->getContent() . "' failed: "
                . $response->getStatusCode() . ': ' . $response->getReasonPhrase()
                . ', response content: ' . $response->getBody()
            );
            throw new ILSException('Problem with Koha REST API.');
        }

        $parsed = [
            'data' => $decodedResult,
            'code' => (int)$response->getStatusCode(),
            'headers' => $response->getHeaders()->toArray(),
        ];
        if (null !== $memoKey) {
            $this->requestMemo[$memoKey] = $parsed;
        }
        return $parsed;
    }

    public function getConfig($function, $params = null)
    {
        $transactionHistorySort = $this->lotsConfig->TransactionHistory->sort;
        $transactionSort = $this->lotsConfig->Transaction->sort;
        if ('getMyTransactionHistory' === $function) {
            if (empty($this->config['TransactionHistory']['enabled'])) {
                return false;
            }
            $limit = $this->config['TransactionHistory']['max_page_size'] ?? 100;
            return [
                'max_results' => $limit,
                'sort' => [
                    '-checkout_date' => 'sort_checkout_date_desc',
                    '+checkout_date' => 'sort_checkout_date_asc',
                    '-checkin_date' => 'sort_return_date_desc',
                    '+checkin_date' => 'sort_return_date_asc',
                    '-due_date' => 'sort_due_date_desc',
                    '+due_date' => 'sort_due_date_asc',
                    '+title' => 'sort_title'
                ],
                'default_sort' => $transactionHistorySort
            ];
        } elseif ('getMyTransactions' === $function) {
            $limit = $this->config['Loans']['max_page_size'] ?? 100;
            return [
                'max_results' => $limit,
                'sort' => [
                    '-checkout_date' => 'sort_checkout_date_desc',
                    '+checkout_date' => 'sort_checkout_date_asc',
                    '-due_date' => 'sort_due_date_desc',
                    '+due_date' => 'sort_due_date_asc',
                    '+title' => 'sort_title'
                ],
                'default_sort' => $transactionSort
            ];
        }

        return $this->config[$function] ?? false;
    }
    

    public function patronLogin($username, $password)
    {
        // A successful login is remembered in the user's own session for
        // patronValidationCacheTime seconds (0 = off), so Koha is not asked to
        // validate the same credentials on every page.
        $lifetime = (int)($this->lotsConfig->Record->patronValidationCacheTime ?? 0);
        $key = null;
        if ($lifetime > 0 && !empty($username) && !empty($password)) {
            $key = hash_hmac(
                'sha256',
                $username . "\0" . $password,
                (string)($this->config['Catalog']['clientSecret'] ?? '')
            );
            $cached = isset($this->sessionCache->lotsPatronValidation)
                ? $this->sessionCache->lotsPatronValidation : null;
            if (is_array($cached) && is_array($cached['patron'] ?? null)
                && hash_equals((string)($cached['key'] ?? ''), $key)
                && time() - (int)($cached['time'] ?? 0) <= $lifetime
            ) {
                return ['cat_password' => $password] + $cached['patron'];
            }
        }

      $parent_info = parent::patronLogin($username, $password);
      if ($parent_info === null) {
          return null;
      }

//      if ($this->userService) {
//          $dbUser = $this->userService->getUserByUsername($username);
//          if ($dbUser && $dbUser->getEmail() != $parent_info['email']) {
//              $this->userService->updateUserEmail($dbUser, $parent_info['email'], true);
//          }
//      }

        if (null !== $key) {
            $patron = $parent_info;
            unset($patron['cat_password']);
            $this->sessionCache->lotsPatronValidation = [
                'key' => $key,
                'time' => time(),
                'patron' => $patron,
            ];
        }

      return $parent_info;
    }


    protected function getTransactions($patron, $params, $checkedIn)
    {
        $pageSize = $params['limit'] ?? 50;
        $sort = $params['sort'] ?? '+due_date';
        if ('+title' === $sort) {
            $sort = '+title|+subtitle';
        } elseif ('-title' === $sort) {
            $sort = '-title|-subtitle';
        }
        $queryParams = [
            '_order_by' => $sort,
            '_page' => $params['page'] ?? 1,
            '_per_page' => $pageSize
        ];
        if ($checkedIn) {
            $queryParams['checked_in'] = '1';
            $arrayKey = 'transactions';
        } else {
            $arrayKey = 'records';
        }
        $result = $this->makeRequest(
            [
                'path' => [
                    'v1', 'contrib', 'kohasuomi', 'patrons', $patron['id'],
                    'checkouts'
                ],
                'query' => $queryParams
            ]
        );

        if (200 !== $result['code']) {
            throw new ILSException('Problem with Koha REST API.');
        }

        if (empty($result['data'])) {
            return [
                'count' => 0,
                $arrayKey => []
            ];
        }
        $transactions = [];
        foreach ($result['data'] as $entry) {
            $dueStatus = false;
            $now = time();
            $dueTimeStamp = strtotime($entry['due_date']);
            if (is_numeric($dueTimeStamp)) {
                if ($now > $dueTimeStamp) {
                    $dueStatus = 'overdue';
                } elseif ($now > $dueTimeStamp - (1 * 24 * 60 * 60)) {
                    $dueStatus = 'due';
                }
            }

            $renewable = $entry['renewable'];
            #$renewals = $entry['renewals'];
            $renewals = isset($entry['renewals']) ? $entry['renewals'] : null;
            $renewLimit = $entry['max_renewals'];
            $message = '';
            if (!$renewable && !$checkedIn) {
                $message = $this->mapRenewalBlockReason(
                    $entry['renewability_blocks']
                );
                $permanent = in_array(
                    $entry['renewability_blocks'],
                    $this->permanentRenewalBlocks
                );
                if ($permanent) {
                    $renewals = null;
                    $renewLimit = null;
                }
            }

            $transaction = [
                'id' => $entry['biblio_id'],
                'checkout_id' => $entry['checkout_id'],
                'item_id' => $entry['item_id'],
                'barcode' => $entry['external_id'] ?? null,
                'title' => $this->getBiblioTitle($entry),
                'volume' => $entry['serial_issue_number'] ?? '',
                'publication_year' => $entry['copyright_date']
                    ?? $entry['publication_year'] ?? '',
                'borrowingLocation' => $this->getLibraryName($entry['library_id']),
                'checkoutDate' => $this->convertDate($entry['checkout_date']),
                'duedate' => $this->convertDate($entry['due_date']),#, true),
                'returnDate' => $this->convertDate($entry['checkin_date']),
                'dueStatus' => $dueStatus,
                'renew' => $renewals,
                'renewLimit' => $renewLimit,
                'renewable' => $renewable,
                'renewals_count' => $entry['renewals_count'],
                'message' => $message
            ];

            $transactions[] = $transaction;
        }

        return [
            'count' => $result['headers']['X-Total-Count'] ?? count($transactions),
            $arrayKey => $transactions
        ];
    }   
    
    /**
     * Helper method to check if debug logging is enabled
     *
     * @return bool True if debug logging is enabled, false otherwise
     */
    protected function isDebugEnabled()
    {
        return isset($this->lotsConfig->Record->enableDebug)
            && $this->lotsConfig->Record->enableDebug == true;
    }

    /**
     * Conditional debug logging method
     *
     * @param string $message Debug message to log
     */
    protected function debugLog($message)
    {
        if ($this->isDebugEnabled()) {
            $this->debug($message);
        }
    }

    /**
     * Get a list of available branches from Koha (excluding hidden ones).
     *
     * @return array List of branches with 'id' and 'name'
     */
    public function getAvailableBranches()
    {
        // Cache the result to avoid multiple API calls
        if ($this->availableBranches === null) {
            $this->availableBranches = [];

            $cachedBranches = $this->getCachedData('lots-available-branches');
            if (is_array($cachedBranches)) {
                $this->availableBranches = $cachedBranches;
                return $this->availableBranches;
            }

            $this->debugLog('Calling getAvailableBranches');

            try {
                // Fetch all branches in one request by setting high _per_page to handle pagination
                $response = $this->makeRequest([
                    'path' => ['v1', 'libraries'],
                    'query' => ['_per_page' => 100]  // Assuming <100 branches; adjust if more
                ]);
                $this->debugLog('Response from /v1/libraries: ' . var_export($response, true));
            } catch (\Exception $e) {
                $this->debugLog('Exception in getAvailableBranches: ' . $e->getMessage());
                return $this->availableBranches;
            }

            if ($response && isset($response['data'])) {
                foreach ($response['data'] as $branch) {
                    if (!isset($branch['hidden']) || $branch['hidden'] != 1) {
                        $this->availableBranches[] = [
                            'id' => $branch['library_id'] ?? $branch['id'] ?? null,
                            'name' => $branch['name'] ?? $branch['branchname'] ?? 'Unnamed Branch',
                        ];
                    }
                }
            } else {
                $this->debugLog('No branches data found in response');
            }

            if (!empty($this->availableBranches)) {
                $this->putCachedData('lots-available-branches', $this->availableBranches, 3600);
            }

            $this->debugLog('Returning branches: ' . var_export($this->availableBranches, true));
        }

        return $this->availableBranches;
    }

    /**
     * Get availability information for a specific branch or all branches if no branch is specified.
     *
     * @param string|null $branchId The branch ID to check, or null for all branches
     * @param string|null $biblionumber The biblionumber to check availability for
     * @return array Array with 'available' and 'total' counts per branch
     */
    public function getAvailability($branchId = null, $biblionumber = null)
    {
        $availability = [];

        $this->debugLog('Calling getAvailability for branch: ' . ($branchId ?? 'all'));
        if (!$biblionumber) {
            $biblionumber = $this->getBiblionumber();
            if (!$biblionumber) {
                $this->debugLog('No biblionumber available, skipping availability check');
                return [];
            }
        }

        try {
            $response = $this->makeRequest(
                [
                    'path' => ['v1', 'contrib', 'kohasuomi', 'availability', 'biblios', $biblionumber, 'search'],
                ]
            );
            $this->debugLog('Response from /v1/contrib/kohasuomi/availability/biblios/' . $biblionumber . '/search: ' . var_export($response, true));
        } catch (\Exception $e) {
            $this->debugLog('Exception in getAvailability: ' . $e->getMessage());
            return [];
        }

        if ($response && isset($response['data']['item_availabilities'])) {
            $availability = $this->summarizeBranchAvailability($response['data']);
        } else {
            $this->debugLog('No items data found in response');
        }

        // If a specific branch is requested, return only that branch's data
        if ($branchId && isset($availability[$branchId])) {
            return $availability[$branchId];
        }

        $this->debugLog('Returning availability: ' . var_export($availability, true));
        return $availability;
    }

    /**
     * Count available and total items per holding library.
     *
     * @param array $data Decoded Koha availability response
     *
     * @return array Branch id => ['available' => int, 'total' => int]
     */
    protected function summarizeBranchAvailability($data)
    {
        $availability = [];
        foreach ($data['item_availabilities'] ?? [] as $item) {
            $holdingLibraryId = $item['holding_library_id'];
            if (!isset($availability[$holdingLibraryId])) {
                $availability[$holdingLibraryId] = [
                    'available' => 0,
                    'total' => 0,
                ];
            }
            $availability[$holdingLibraryId]['total']++;
            if ($item['availability']['available']) {
                $availability[$holdingLibraryId]['available']++;
            }
        }
        return $availability;
    }

    /**
     * Get per-branch availability for several records at once.
     *
     * Cached entries are reused, the rest is fetched from Koha in parallel.
     *
     * @param array $biblionumbers Biblionumbers (alphanumeric only)
     *
     * @return array Biblionumber => availability as returned by getAvailability(),
     * or null if Koha could not be reached for that record
     */
    public function getAvailabilityBatch(array $biblionumbers)
    {
        $result = [];
        $missing = [];
        foreach (array_unique($biblionumbers) as $id) {
            $cached = $this->getCachedData('lots-availability|' . $id);
            $result[$id] = is_array($cached) ? $cached : null;
            if ($result[$id] === null) {
                $missing[] = $id;
            }
        }

        $lifetime = (int)($this->lotsConfig->Record->availabilityCacheTime ?? 60);
        foreach ($this->fetchAvailabilityInParallel($missing) as $id => $availability) {
            $result[$id] = $availability;
            if ($availability !== null && $lifetime > 0) {
                $this->putCachedData('lots-availability|' . $id, $availability, $lifetime);
            }
        }
        return $result;
    }

    /**
     * Fetch availability for the given records from Koha in parallel.
     *
     * @param array $biblionumbers Biblionumbers to fetch
     *
     * @return array Biblionumber => branch availability, or null on failure
     */
    protected function fetchAvailabilityInParallel(array $biblionumbers)
    {
        $requests = [];
        foreach ($biblionumbers as $id) {
            $requests[$id] = 'v1/contrib/kohasuomi/availability/biblios/'
                . rawurlencode($id) . '/search';
        }

        $results = array_fill_keys($biblionumbers, null);
        foreach ($this->fetchInParallel($requests) as $id => $response) {
            if ($response === null) {
                continue;
            }
            if ($response['code'] >= 200 && $response['code'] < 300
                && is_array($response['data'])
            ) {
                $results[$id] = $this->summarizeBranchAvailability($response['data']);
            } elseif ($response['code'] >= 400 && $response['code'] < 500) {
                $results[$id] = [];
            }
        }
        return $results;
    }

    /**
     * Check in parallel whether the patron may place a title level hold.
     *
     * Patron blocks are checked first. The answers are cached per patron and
     * record for a short time and are never shared between patrons.
     *
     * @param array $biblionumbers Biblionumbers to check
     * @param array $patron        Patron as returned by patronLogin()
     *
     * @return array Biblionumber => bool (false if blocked or Koha did not answer)
     */
    public function getTitleHoldsBatch(array $biblionumbers, array $patron)
    {
        $result = array_fill_keys($biblionumbers, false);
        if (empty($biblionumbers) || empty($patron['id']) || $this->getPatronBlocks($patron)) {
            return $result;
        }

        $patronId = $patron['id'];
        $requests = [];
        foreach ($biblionumbers as $id) {
            $cached = $this->getCachedData("lots-hold|$patronId|$id");
            if (is_array($cached)) {
                $result[$id] = !empty($cached['valid']);
            } else {
                $requests[$id] = 'v1/contrib/kohasuomi/availability/biblios/'
                    . rawurlencode($id) . '/hold?patron_id=' . rawurlencode($patronId);
            }
        }

        $lifetime = (int)($this->lotsConfig->Record->holdCheckCacheTime ?? 30);
        foreach ($this->fetchInParallel($requests) as $id => $response) {
            if ($response === null) {
                continue;
            }
            $valid = $response['code'] >= 200 && $response['code'] < 300
                && !empty($response['data']['availability']['available']);
            $result[$id] = $valid;
            if ($response['code'] >= 200 && $response['code'] < 300 && $lifetime > 0) {
                $this->putCachedData("lots-hold|$patronId|$id", ['valid' => $valid], $lifetime);
            }
        }
        return $result;
    }

    /**
     * Forget the cached hold check when the patron places a hold.
     *
     * {@inheritDoc}
     */
    public function placeHold($holdDetails)
    {
        $result = parent::placeHold($holdDetails);
        if (!empty($holdDetails['patron']['id']) && !empty($holdDetails['id'])) {
            $this->removeCachedData(
                'lots-hold|' . $holdDetails['patron']['id'] . '|' . $holdDetails['id']
            );
        }
        return $result;
    }

    /**
     * GET several Koha API paths with curl_multi in one session, so the
     * connection is reused. At most availabilityMaxParallel requests are in
     * flight at once (1 = one at a time).
     *
     * @param array $requests Key => path relative to the API host, with query
     *
     * @return array Key => ['code' => int, 'data' => decoded JSON or null], or
     * null if the request failed
     */
    protected function fetchInParallel(array $requests)
    {
        $results = array_fill_keys(array_keys($requests), null);
        if (empty($requests)) {
            return $results;
        }

        $timeout = max(1, (int)($this->lotsConfig->Record->availabilityTimeout ?? 10));
        $maxParallel = max(1, (int)($this->lotsConfig->Record->availabilityMaxParallel ?? 4));
        $baseUrl = rtrim($this->config['Catalog']['host'], '/') . '/';
        $verifyHost = !isset($this->config['Http']['ssl_verify_peer_name'])
            || $this->config['Http']['ssl_verify_peer_name'];
        $http2 = '1.1' !== (string)($this->lotsConfig->Record->availabilityHttpVersion ?? '2');

        $token = $this->getOAuth2Token();
        $renewed = false;
        $pending = array_keys($requests);

        $multi = curl_multi_init();
        if ($http2) {
            curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
        }

        while (!empty($pending)) {
            $unauthorized = [];
            foreach (array_chunk($pending, $maxParallel) as $chunk) {
                $handles = [];
                foreach ($chunk as $key) {
                    $handle = curl_init($baseUrl . $requests[$key]);
                    curl_setopt_array(
                        $handle,
                        [
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => $timeout,
                            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                            CURLOPT_USERAGENT => 'VuFind',
                            CURLOPT_HTTP_VERSION => $http2 ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_1_1,
                            CURLOPT_PIPEWAIT => $http2,
                            CURLOPT_HTTPHEADER => [
                                'Authorization: ' . $token,
                                'Accept: application/json',
                            ],
                            CURLOPT_SSL_VERIFYHOST => $verifyHost ? 2 : 0,
                        ]
                    );
                    curl_multi_add_handle($multi, $handle);
                    $handles[$key] = $handle;
                }

                do {
                    $status = curl_multi_exec($multi, $running);
                    if ($running && curl_multi_select($multi, 1.0) === -1) {
                        usleep(1000);
                    }
                } while ($running && $status === CURLM_OK);

                foreach ($handles as $key => $handle) {
                    $code = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
                    if ($code === 401) {
                        $unauthorized[] = $key;
                    } elseif ($code > 0 && $code < 500) {
                        $data = json_decode((string)curl_multi_getcontent($handle), true);
                        $results[$key] = ['code' => $code, 'data' => is_array($data) ? $data : null];
                    } else {
                        $this->logError(
                            "Koha request {$requests[$key]} failed: HTTP $code "
                            . curl_error($handle)
                        );
                    }
                    curl_multi_remove_handle($multi, $handle);
                    curl_close($handle);
                }
            }

            if (empty($unauthorized) || $renewed) {
                break;
            }
            $token = $this->getOAuth2Token(true);
            $renewed = true;
            $pending = $unauthorized;
        }
        curl_multi_close($multi);
        return $results;
    }

    /**
     * Get the biblionumber for the current record.
     *
     * @return string|null Biblionumber or null if not available
     */
    protected function getBiblionumber()
    {
        if (isset($this->driver) && method_exists($this->driver, 'getUniqueID')) {
            return $this->driver->getUniqueID();
        }
        return null;
    }


    /**
     * Override to enrich holding entries with item_type_id,
     * collection_code_description and location_description from Koha API.
     * Base VuFind driver does not include these fields in $entry.
     *
     * {@inheritDoc}
     */
    protected function getItemStatusesForBiblio($id, $patron = null, array $options = [])
    {
        $results = parent::getItemStatusesForBiblio($id, $patron, $options);

        // LotsLerum-160: on loan + hold should show "Utlånad", not "Reserverad".
        // Parent collapses a copy that is both checked out and reserved into
        // status "On Hold" but keeps both in status_array (["Borrowed","On Hold"]).
        // When that combination is present, prefer the loan status.
        // NOTE: ported from lots-8.0 (verified there on live data); verify on a
        // running VuFind 11 instance during the upgrade, as the parent result
        // shape may differ.
        if (is_array($results)) {
            foreach ($results as &$lotsEntry) {
                if (is_array($lotsEntry)
                    && ($lotsEntry['status'] ?? null) === 'On Hold'
                    && in_array('Borrowed', $lotsEntry['status_array'] ?? [], true)
                ) {
                    $lotsEntry['status'] = 'Checked Out';
                }
            }
            unset($lotsEntry);
        }

        if (empty($results['holdings'])) {
            return $results;
        }

        // Fetch raw item data from the same endpoint to get fields
        // not mapped by the parent driver.
        $requestParams = [
            'path' => [
                'v1', 'contrib', 'kohasuomi', 'availability', 'biblios', $id,
                'search',
            ],
            'errors' => true,
            'query' => [],
        ];
        if (($options['itemLimit'] ?? 0) > 0) {
            $requestParams['query'] = [
                'limit'  => $options['itemLimit'],
                'offset' => $options['offset'],
            ];
        }

        $result = $this->makeRequest($requestParams);
        if (empty($result['data']['item_availabilities'])) {
            return $results;
        }

        // Index raw items by item_id for O(1) lookup
        $rawItems = [];
        foreach ($result['data']['item_availabilities'] as $item) {
            $rawItems[$item['item_id']] = $item;
        }

        // Enrich each holding entry with additional fields
        foreach ($results['holdings'] as &$entry) {
            $raw = $rawItems[$entry['item_id']] ?? [];
            $entry['item_type_id']                = $raw['item_type_id'] ?? '';
            $entry['collection_code_description'] = $raw['collection_code_description'] ?? '';
            $entry['location_description']        = $raw['location_description'] ?? '';
        }
        unset($entry);

        return $results;
    }

    /**
     * Override to translate hold error messages that come directly from the
     * Koha REST API and are not covered by the parent switch-case (LotsLerum-160).
     *
     * @param string $error Error message
     *
     * @return array
     */
    protected function holdError($error)
    {
        $this->debugLog('holdError received: ' . var_export($error, true));

        switch ($error) {
        case 'The supplied pickup location is not valid':
            $error = 'lots_hold_invalid_pickup_location';
            break;
        }

        return parent::holdError($error);
    }
}
