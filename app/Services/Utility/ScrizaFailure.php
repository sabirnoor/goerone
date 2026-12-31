<?php

namespace App\Services\Utility;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ScrizaFailure extends HttpException
{
    // Never return raw transport exceptions, arbitrary vendor text or account values.
    private const FALLBACK = [
        'get-provider' => 'We could not load providers. Refresh the provider list and try again.',
        'find-operator' => 'We could not identify your operator. Check your mobile number and try again.',
        'prepaid-plan' => 'We could not load prepaid plans. Please try again later.',
        'provider-validation' => 'We could not check the bill provider. Check your selection and try again.',
        'bill-verify' => 'We could not fetch your bill. Check the provider and account details, then try again. No payment was made.',
        'dth-customer-info' => 'We could not verify your DTH account. Check the operator and subscriber ID.',
        'dth-plans' => 'We could not load DTH plans. Please try again later.',
        'dth-roffer' => 'DTH special offers are temporarily unavailable. You can still choose a regular plan.',
        'r-offer' => 'Special offers are temporarily unavailable. You can still choose a regular plan.',
        'check-balance' => 'Could not retrieve the provider balance.',
    ];

    public readonly string $errorCode;

    public function __construct(string $operation, mixed $data = null, int $httpStatus = 503, ?string $service = null)
    {
        $message = $data['message'] ?? $data['msg'] ?? $data['error'] ?? null;
        $message = is_string($message) ? trim($message) : '';
        $key = strtolower(rtrim($message, '.'));
        $known = match ($operation) {
            'bill-verify', 'provider-validation' => [
                'incorrect / invalid customer account' => 'INVALID_CUSTOMER_ACCOUNT',
                'invalid consumer number' => 'INVALID_CONSUMER_NUMBER',
                'invalid customer account' => 'INVALID_CUSTOMER_ACCOUNT',
                'no bill due' => 'NO_BILL_DUE',
                'payment received for the billing period - no bill due' => 'NO_BILL_DUE',
            ],
            'find-operator', 'prepaid-plan', 'r-offer' => [
                'invalid mobile number' => 'INVALID_MOBILE_NUMBER',
                'operator not found' => 'OPERATOR_NOT_FOUND',
                'no plans found' => 'NO_PLANS',
                'no offers available' => 'NO_OFFERS',
            ],
            'dth-customer-info', 'dth-plans', 'dth-roffer' => [
                'invalid subscriber id' => 'INVALID_SUBSCRIBER',
                'invalid customer id' => 'INVALID_SUBSCRIBER',
                'incorrect / invalid customer account' => 'INVALID_CUSTOMER_ACCOUNT',
                'no plans found' => 'NO_PLANS',
                'no offers available' => 'NO_OFFERS',
            ],
            default => [],
        };
        if ($service === 'mobile_postpaid') {
            $known['consumer belongs to prepaid category, please enter valid postpaid input to proceed further'] = 'PREPAID_NUMBER';
        }
        $this->errorCode = $known[$key] ?? 'PROVIDER_UNAVAILABLE';
        parent::__construct($httpStatus, isset($known[$key]) ? $message : (self::FALLBACK[$operation] ?? 'Provider unavailable.'));
    }

    public function details(): array
    {
        return ['error_code' => $this->errorCode, 'customer_message' => $this->getMessage()];
    }

    public function render()
    {
        return response()->json($this->details() + ['message' => $this->getMessage()], $this->getStatusCode())
            ->header('Cache-Control', 'no-store');
    }
}
