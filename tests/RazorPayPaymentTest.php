<?php namespace Responsiv\Pay\Tests;

use Http;
use PluginTestCase;
use October\Rain\Database\Model;
use Responsiv\Pay\Models\Invoice;
use Responsiv\Pay\Models\PaymentMethod;
use Responsiv\Pay\PaymentTypes\RazorPayPayment;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * RazorPayPaymentTest validates the RazorPay popup verification step.
 */
class RazorPayPaymentTest extends PluginTestCase
{
    /**
     * @var string keySecret signs the test payments
     */
    protected $keySecret = 'test_secret';

    //
    // Helpers
    //

    /**
     * createPaymentMethod creates a RazorPay payment method
     */
    protected function createPaymentMethod(): PaymentMethod
    {
        $method = new PaymentMethod;
        $method->name = 'RazorPay';
        $method->code = 'razorpay';
        $method->class_name = RazorPayPayment::class;
        $method->test_mode = true;
        $method->key_id = 'rzp_test_key';
        $method->key_secret = $this->keySecret;
        $method->save();

        return PaymentMethod::find($method->id);
    }

    /**
     * createInvoice creates an invoice payable by the given method
     */
    protected function createInvoice(PaymentMethod $method, int $total): Invoice
    {
        Model::unguard();
        $invoice = Invoice::create([
            'payment_method_id' => $method->id,
            'currency_code' => 'INR',
            'total' => $total,
            'subtotal' => $total,
        ]);
        Model::reguard();

        return Invoice::find($invoice->id);
    }

    /**
     * fakeOrder fakes the RazorPay order lookup
     */
    protected function fakeOrder(string $orderId, string $receipt, int $amount): void
    {
        Http::fake([
            "api.razorpay.com/v1/orders/{$orderId}" => Http::response([
                'id' => $orderId,
                'receipt' => $receipt,
                'amount' => $amount,
                'currency' => 'INR',
                'status' => 'paid',
            ], 200),
        ]);
    }

    /**
     * verifyPayment sends a signed popup response to the verify access point
     */
    protected function verifyPayment(PaymentMethod $method, Invoice $invoice, string $orderId, ?string $signature = null)
    {
        $paymentId = 'pay_test123';

        request()->merge([
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => $signature ?? hash_hmac('sha256', $orderId . '|' . $paymentId, $this->keySecret),
        ]);

        return $method->getDriverObject()->processVerifyPayment([$invoice->hash]);
    }

    /**
     * assertVerifyRejected asserts the callback is rejected with the given error
     */
    protected function assertVerifyRejected(string $expectedError, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected the payment verification to be rejected.');
        }
        catch (HttpResponseException $ex) {
            $this->assertEquals($expectedError, $ex->getResponse()->getData(true)['error']);
        }
    }

    //
    // Verify Payment Tests
    //

    /**
     * testVerifyPaymentMarksInvoicePaid
     */
    public function testVerifyPaymentMarksInvoicePaid()
    {
        $method = $this->createPaymentMethod();
        $invoice = $this->createInvoice($method, 50000);
        $this->fakeOrder('order_A', $invoice->getUniqueId(), 50000);

        $response = $this->verifyPayment($method, $invoice, 'order_A');

        $this->assertArrayHasKey('cms_redirect', $response->getData(true));
        $this->assertNotNull($invoice->isPaymentProcessed(true));
    }

    /**
     * testVerifyPaymentRejectsOrderFromAnotherInvoice
     */
    public function testVerifyPaymentRejectsOrderFromAnotherInvoice()
    {
        $method = $this->createPaymentMethod();
        $cheapInvoice = $this->createInvoice($method, 100);
        $invoice = $this->createInvoice($method, 50000);
        $this->fakeOrder('order_A', $cheapInvoice->getUniqueId(), 100);

        $this->assertVerifyRejected('Invalid invoice number', function() use ($method, $invoice) {
            $this->verifyPayment($method, $invoice, 'order_A');
        });

        $this->assertNull($invoice->isPaymentProcessed(true));
    }

    /**
     * testVerifyPaymentRejectsAmountMismatch
     */
    public function testVerifyPaymentRejectsAmountMismatch()
    {
        $method = $this->createPaymentMethod();
        $invoice = $this->createInvoice($method, 50000);
        $this->fakeOrder('order_A', $invoice->getUniqueId(), 100);

        $this->assertVerifyRejected('Invalid invoice total - order total received is: 100', function() use ($method, $invoice) {
            $this->verifyPayment($method, $invoice, 'order_A');
        });

        $this->assertNull($invoice->isPaymentProcessed(true));
    }

    /**
     * testVerifyPaymentRejectsFailedOrderLookup
     */
    public function testVerifyPaymentRejectsFailedOrderLookup()
    {
        $method = $this->createPaymentMethod();
        $invoice = $this->createInvoice($method, 50000);
        Http::fake([
            'api.razorpay.com/v1/orders/*' => Http::response([
                'error' => ['description' => 'The id provided does not exist'],
            ], 400),
        ]);

        $this->assertVerifyRejected('Payment verification failed', function() use ($method, $invoice) {
            $this->verifyPayment($method, $invoice, 'order_A');
        });

        $this->assertNull($invoice->isPaymentProcessed(true));
        $this->assertTrue($invoice->payment_log()->where('is_success', false)->exists());
    }

    /**
     * testVerifyPaymentRejectsInvalidSignature
     */
    public function testVerifyPaymentRejectsInvalidSignature()
    {
        $method = $this->createPaymentMethod();
        $invoice = $this->createInvoice($method, 50000);
        Http::fake();

        $this->assertVerifyRejected('Payment verification failed', function() use ($method, $invoice) {
            $this->verifyPayment($method, $invoice, 'order_A', 'invalid');
        });

        $this->assertNull($invoice->isPaymentProcessed(true));
        Http::assertNothingSent();
    }
}
