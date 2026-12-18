<?php

/** @noinspection PhpUnused */

/**
 * Copyright (c) 2020.  All rights reserved for Globe One Software
 */

namespace App\Http\Controllers;

use App\Http\Resources\PaymentResponseResource;
use App\Manager\BookingManager;
use App\Models\Booking;
use App\Models\TicketPayment;
use App\Services\FreeTicketService;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\InvalidArgumentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OrangeMoneyController extends Controller
{
    private BookingManager $bookingManager;

    private LoggerInterface $logger;

    public function __construct(BookingManager $bookingManager, LoggerInterface $logger)
    {

        $this->bookingManager = $bookingManager;
        $this->logger = $logger;
    }

    /**
     * The paid booking(s) are identified by the metadata sent when the payment was initiated, never by the
     * payer's phone number: a customer may pay for someone else.
     */
    public function orangeMoneyPaymentSuccessCallBack(Request $request): Response
    {

        $this->logger->alert('OM payment endpoint called with request data ::::: '.$request->getContent());
        $data = $request->json()->all();
        if (isset($data['status']) && isset($data['customer'])) {
            if ($data['status'] == 'SUCCESS') {
                try {
                    $metadata = $data['metadata'] ?? [];
                    if (($metadata['type'] ?? null) === 'multiple_booking' && isset($metadata['group_id'])) {
                        $this->savePaymentForBookingGroup($metadata['group_id']);
                    } elseif (isset($metadata['booking_id'])) {
                        $this->savePaymentForSingleBooking($metadata['booking_id']);
                    } else {
                        Log::error('OM payment without usable metadata, request data is '.$request->getContent());
                    }
                } catch (Exception $e) {
                    $this->logger->error('Unable to save OM payment : '.$e->getMessage().' request data is '.$request->getContent());
                }
            } else {
                Log::error('OM payment failed with status '.$data['status'].' request data is '.$request->getContent());

            }
        } else {
            Log::error('OM payment failed, the data object does not contain all fields : Here is content of request'
                .$request->getContent());
        }

        return new Response('OM url called');

    }

    /**
     * @throws Exception
     */
    private function savePaymentForSingleBooking(int|string $bookingId): void
    {
        $booking = Booking::find($bookingId);
        if ($booking == null) {
            throw new ModelNotFoundException('Om paiement failed : Booking with id '.$bookingId.' not found');
        }
        if (! $booking->hasTicket()) {
            $this->bookingManager->saveTicketPayementForOnlineUsers($booking, $this->logger, 'om');
        } else {
            app(FreeTicketService::class)->alertSupervisorIfPaidForFreeTicket($booking, 'om');
        }
    }

    /**
     * @throws Exception
     */
    private function savePaymentForBookingGroup(int|string $groupId): void
    {
        $bookings = Booking::whereGroupId($groupId)->get();
        if ($bookings->isEmpty()) {
            throw new ModelNotFoundException('Om paiement failed : Booking group with group id '.$groupId.' not found');
        }

        $this->bookingManager->saveTicketPaymentMultipleBooking(
            depart: $bookings->first()->depart,
            bus: null,
            bookings: $bookings,
            logger: $this->logger,
            payment_method: 'om',
            data: []);

        TicketPayment::whereGroupId($groupId)
            ->wherePayementMethod('om')
            ->whereStatus(TicketPayment::STATUS_PENDING)
            ->update(['status' => TicketPayment::STATUS_SUCCESS]);
    }

    /**
     * @throws RequestException
     */
    public function getAccessTokenOM()
    {

        $response = Http::asForm()
            ->withHeaders([
                'Accept' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic '.config('app.om_api_key_base_64_encoded'),
            ])->post('https://api.orange-sonatel.com/oauth/token',
                [
                    'grant_type' => 'client_credentials',
                ]
            );
        $response->throw();

        $accessTokens = $response->json();

        return $accessTokens['access_token'];
    }

    /**
     * @throws GuzzleException
     */
    public function initOMPayment($data): PaymentResponseResource
    {
        if (! isset($data['amount']) || ! isset($data['customer']) || ! isset($data['metadata']) || ! is_array($data['metadata'])) {
            throw new InvalidArgumentException('amount, customer and metadata should be present in the request');
        }

        try {

            $amount = $data['amount'];
            $customerNumber = $data['customer'];
            $metadata = $data['metadata'];
            $requestData =
                [
                    'amount' => [
                        'unit' => 'XOF',
                        'value' => $amount,
                    ],
                    'customer' => [
                        'id' => $customerNumber,
                        'idType' => 'MSISDN',
                        'walletType' => 'PRINCIPAL',
                    ],
                    'method' => 'QRCODE',
                    'partner' => [
                        'encryptedPinCode' => config('app.om_merchant_encrypted_pin'),
                        'id' => config('app.om_merchant_msisdn'),
                        'idType' => 'MSISDN',
                        'walletType' => 'PRINCIPAL',
                    ],
                    'reference' => 'globesoft.'.now()->timestamp,
                    'metadata' => $metadata,
                    'receiveNotification' => true,
                ];
            $headers = $this->omHeaders();
            $response = Http::asJson()
                ->withHeaders($headers)
                ->post('https://api.orange-sonatel.com/api/eWallet/v1/payments', $requestData);
            $response->throw();
            try {
                $response->throw();

                return new PaymentResponseResource($response, paymentMethod: 'om');
            } catch (RequestException $e) {
                $this->logger->error($e->getMessage());

                return new PaymentResponseResource($e->response, paymentMethod: 'om');
            }
        } catch (ConnectionException|RequestException $e) {
            $this->logger->error($e->getMessage());

            return new PaymentResponseResource($e->response, paymentMethod: 'om');
        }
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function balance(): JsonResponse
    {
        $reqBody = [
            'idType' => 'MSISDN',
            'encryptedPinCode' => config('app.om_merchant_encrypted_pin'),
            'id' => config('app.om_merchant_msisdn'),
            'wallet' => 'PRINCIPAL',
        ];
        $headers = $this->omHeaders();
        $response = Http::asJson()
            ->withHeaders($headers)
            ->post('https://api.orange-sonatel.com/api/eWallet/v1/account/retailer/balance', $reqBody);
        $response->throw();
        $data = $response->json();

        return new JsonResponse(['balance' => $data['value']]);
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function transactions(): JsonResponse
    {
        $headers = $this->omHeaders();
        $response = Http::asJson()->withHeaders($headers)
            ->get('https://api.orange-sonatel.com/api/eWallet/v1/transactions?size=300');

        return new JsonResponse($response->json());

    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function withdraw(Request $request): JsonResponse
    {

        $content = $request->validate([
            'amount' => 'required|integer',
            'secretCode' => 'required',
            'phoneNumber' => 'required']);

        if ($content) {
            $phoneNumber = $content['phoneNumber'];
            $amount = $content['amount'];
            $secretCode = $content['secretCode'];

            if ($secretCode == config('app.om_secret_code')) {
                $reqBody = [
                    'partner' => [
                        'idType' => 'MSISDN',
                        'id' => config('app.om_merchant_msisdn'),
                        'encryptedPinCode' => config('app.om_merchant_encrypted_pin'),
                    ],
                    'customer' => [
                        'idType' => 'MSISDN',
                        'id' => $phoneNumber,
                    ],
                    'amount' => [
                        'value' => $amount,
                        'unit' => 'XOF',
                    ],
                    'reference' => '',
                    'receiveNotification' => true,
                ];
                $headers = $this->omHeaders();
                try {
                    $response = Http::asJson()->withHeaders($headers)
                        ->post('https://api.orange-sonatel.com/api/eWallet/v1/cashins', $reqBody);
                    $response->throw();
                } catch (ConnectionException|RequestException $e) {
                    return \response()->json(['message' => $e->getMessage()], 422);

                }

                return \response()->json($response->json());
            } else {
                return \response()->json(['message' => 'bad request: invalid withdraw secret code'], 422);

            }
        } else {
            throw new HttpException(400, 'bad request: amount and secret code should be present');
        }
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function omHeaders(): array
    {
        $accessToken = $this->getAccessTokenOM();

        return [
            'Authorization' => 'Bearer '.$accessToken,
            'Accept' => 'application/json',

        ];
    }
}
