<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace Fena\PaymentSDK;

use Fena\PaymentSDK\Helper\NumberFormatter;

/**
 * Fena Payment SDK — create-and-process + currency echo assertions.
 *
 * EU Banks Update: presentment currency + bankAccount currency checks.
 * TEMP: card / checkout paymentMethod cases commented — Pay by Bank (link) only.
 */
class Payment
{
    private $endpoint = 'https://epos.api.stage-gcp.fena.co/open/payments/single/create-and-process';
    private $checkEndpoint = 'https://epos.api.stage-gcp.fena.co/public/payment-flow/payment/';

    protected $refNumber;
    protected $orderId;
    protected $amount;
    protected $user;
    protected $provider;
    protected $items = [];
    protected $deliveryAddress;
    protected $reference = null;
    protected $hashedId;
    protected $bankAccount;
    protected $customRedirectURL = null;
    protected $connection;
    protected $currency = 'GBP';

    // New fields for conditional logic
    protected $paymentType = 'bank'; // bank, card, checkout
    protected $dueDate = null;

    /**
     * @param Connection $connection
     * @param string $amount
     * @param string $reference
     * @param string $bankAccount
     * @param string|null $customRedirectURL
     * @return Error|Payment
     */
    public static function createPayment(
        Connection $connection,
        string $amount,
        string $reference,
        string $bankAccount,
        ?string $customRedirectURL = null
    ) {
        if ($amount == '' || $amount == '0.00' || (float) $amount < 0) {
            return new Error(Errors::CODE_4);
        }

        if (!NumberFormatter::validateTwoDecimals($amount)) {
            return new Error(Errors::CODE_5);
        }

        if (strlen($reference) > 12) {
            return new Error(Errors::CODE_6);
        }

        return new Payment($connection, $reference, $amount, $bankAccount, $customRedirectURL);
    }

    private function __construct(
        Connection $connection,
        string $orderId,
        string $amount,
        string $bankAccount,
        ?string $customRedirectURL = null
    ) {
        $this->connection = $connection;
        $this->refNumber = $orderId;
        $this->amount = $amount;
        $this->bankAccount = $bankAccount;
        if (!is_null($customRedirectURL)) {
            $this->customRedirectURL = $customRedirectURL;
        }
    }

    public function setUser(?User $user): Payment
    {
        $this->user = $user;
        return $this;
    }

    public function setProvider(?Provider $provider): Payment
    {
        $this->provider = $provider;
        return $this;
    }

    public function addItem(Item $item): Payment
    {
        $this->items[] = $item->toArray();
        return $this;
    }

    public function setDeliveryAddress(?DeliveryAddress $deliveryAddress): Payment
    {
        $this->deliveryAddress = $deliveryAddress;
        return $this;
    }

    public function setPaymentType(string $type): Payment
    {
        $this->paymentType = $type;
        return $this;
    }

    public function setDueDate(string $dueDate): Payment
    {
        $this->dueDate = $dueDate;
        return $this;
    }

    /**
     * Presentment currency for create-and-process (defaults to GBP when omitted by older callers).
     */
    public function setCurrency(string $currency): Payment
    {
        $currency = strtoupper(trim($currency));
        if ($currency !== '') {
            $this->currency = $currency;
        }
        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function process()
    {
        $curl = curl_init();
        $payload = [
            'reference' => $this->refNumber,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'bankAccount' => $this->bankAccount,
            'customerEmail' => '',
            'customerName' => '',
            'items' => $this->items,
        ];

        if (!is_null($this->customRedirectURL)) {
            $payload['customRedirectUrl'] = $this->customRedirectURL;
        }

        if ($this->user instanceof User) {
            $payload['customerEmail'] = $this->user->getEmail();
            $payload['customerName'] = $this->user->getFirstName() . ' ' . $this->user->getLastName();
        }

        if ($this->deliveryAddress instanceof DeliveryAddress) {
            $payload['deliveryAddress'] = [
                'addressLine1' => $this->deliveryAddress->getAddressLine1(),
                'addressLine2' => $this->deliveryAddress->getAddressLine2(),
                'zipCode' => $this->deliveryAddress->getPostCode(),
                'city' => $this->deliveryAddress->getCity(),
                'country' => $this->deliveryAddress->getCountry()
            ];
        }

        // Handle payment type logic
        // -------------------------------------------------------------------------
        // EU Banks Update — TEMP: card provider unavailable.
        // Only Pay by Bank (Open Banking / type=link) is active.
        // Restore: uncomment the card/checkout cases below.
        // -------------------------------------------------------------------------
        switch ($this->paymentType) {
            /*
            case 'card':
                $payload['paymentMethod'] = 'fena_stripe';

                if ($this->dueDate) {
                    $payload['dueDate'] = $this->dueDate;
                }
                break;

            case 'checkout':
                $payload['paymentMethod'] = 'fena_stripe';
                $payload['isDoublePayment'] = true;
                if ($this->dueDate) {
                    $payload['dueDate'] = $this->dueDate;
                }
                break;
            */

            case 'bank':
            default:
                $payload['type'] = 'link';
                break;
        }

        $headers = [
            'Content-Type: application/json',
            'secret-key: ' . $this->connection->getIntegrationSecret(),
            'integration-id: ' . $this->connection->getIntegrationId(),
        ];

        curl_setopt($curl, CURLOPT_URL, $this->endpoint);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload));

        $response = curl_exec($curl);

        if (curl_error($curl)) {
            return new Error(Errors::CODE_22);
        }

        $decodedData = json_decode($response, true);

        if (empty($decodedData['created']) || !isset($decodedData['result']) || !is_array($decodedData['result'])) {
            return new Error(Errors::CODE_22);
        }

        $result = $decodedData['result'];

        // Step 4 — post-create assertion (plugin-integration.md)
        $assert = $this->assertCurrencyEcho($result);
        if ($assert instanceof Error) {
            return $assert;
        }

        if (empty($result['link']) || !is_string($result['link'])) {
            return new Error(Errors::CODE_31);
        }

        $link = $result['link'];
        $pos = strpos($link, '=');
        $this->hashedId = $pos !== false ? substr($link, $pos + 1) : '';

        return $link;
    }

    /**
     * Assert the response presentment currency matches what we sent, and the
     * receiver bank currency matches the exact currency-specific account selected.
     * Absent bankAccount.currency means GBP.
     *
     * @param array $result
     * @return true|Error
     */
    private function assertCurrencyEcho(array $result)
    {
        $expected = strtoupper((string) $this->currency);

        $resultCurrency = isset($result['currency']) ? strtoupper((string) $result['currency']) : '';
        if ($resultCurrency !== $expected) {
            return new Error(Errors::CODE_29);
        }

        $bankCurrency = 'GBP';
        if (isset($result['bankAccount']) && is_array($result['bankAccount'])) {
            $raw = $result['bankAccount']['currency'] ?? null;
            if ($raw !== null && $raw !== '') {
                $bankCurrency = strtoupper((string) $raw);
            }
        }

        $expectedBank = $expected;
        if ($bankCurrency !== $expectedBank) {
            return new Error(Errors::CODE_30);
        }

        return true;
    }

    public function manuallyCheckStatus()
    {
        return $this->checkStatusByHashedId($this->hashedId);
    }

    public function checkStatusByHashedId(string $hashed)
    {
        $curl = curl_init();
        $headers = ['Content-Type: application/json'];
        curl_setopt($curl, CURLOPT_URL, $this->checkEndpoint . $hashed);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);

        $response = curl_exec($curl);

        if (curl_error($curl)) {
            return new Error(Errors::CODE_22);
        }

        $decodedData = json_decode($response, true);
        return $decodedData ?: new Error(Errors::CODE_22);
    }

    public function getHashedId()
    {
        return $this->hashedId;
    }
}
