<?php

namespace Tests\Feature\Requirement6;

use App\Grpc\Warehouse\StockResponse;
use App\Logging\CorrelationId;
use App\Messaging\Outbox\OutboxMessage;
use App\Messaging\RabbitMq\RabbitMqOutboxPublisher;
use App\Services\Warehouse\GrpcWarehouseGateway;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Mockery;
use Modules\Notifications\Messaging\OrderCreatedEmailConsumer;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use ReflectionMethod;
use Tests\Feature\Requirement1\ApiTestCase;
use Tests\Feature\Warehouse\ScriptedWarehouseStub;

/**
 * Requirement 6: one correlation id from the HTTP request to the Warehouse call,
 * the outbox event, the RabbitMQ message and the worker's log lines.
 */
class CorrelationIdTest extends ApiTestCase
{
    private const ID = 'test-corr-0001';

    protected function setUp(): void
    {
        parent::setUp();
        Context::flush();
    }

    public function test_every_response_carries_a_new_id_when_the_caller_sent_none(): void
    {
        $first = $this->getJson('/api/v1/products')->headers->get(CorrelationId::HEADER);
        $second = $this->getJson('/api/v1/products')->headers->get(CorrelationId::HEADER);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $first);
        $this->assertNotSame($first, $second);
    }

    public function test_a_valid_incoming_id_is_kept_and_an_unsafe_one_is_replaced(): void
    {
        $kept = $this->getJson('/api/v1/products', [CorrelationId::HEADER => self::ID]);
        $this->assertSame(self::ID, $kept->headers->get(CorrelationId::HEADER));

        // A newline would let a caller forge a second log line.
        $replaced = $this->getJson('/api/v1/products', [CorrelationId::HEADER => "abc\n{\"level\":\"ERROR\"}"]);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $replaced->headers->get(CorrelationId::HEADER));
    }

    public function test_the_order_event_in_the_outbox_carries_the_request_id(): void
    {
        $product = $this->makeProduct(['stock' => 5]);
        $this->actingAsApi($this->makeUser('customer'));

        $this->postOrder(['items' => [['product_id' => $product->id, 'quantity' => 1]]], [CorrelationId::HEADER => self::ID])
            ->assertStatus(201)
            ->assertHeader(CorrelationId::HEADER, self::ID);

        $event = OutboxMessage::sole();
        $this->assertSame(self::ID, $event->payload['correlation_id']);
        $this->assertSame(self::ID, $event->correlationId());
    }

    public function test_the_warehouse_call_sends_the_id_as_grpc_metadata(): void
    {
        $stub = new ScriptedWarehouseStub([[new StockResponse(), \Grpc\STATUS_OK], [new StockResponse(), \Grpc\STATUS_OK]]);
        $gateway = new GrpcWarehouseGateway($stub, 1000, 2500, 1500, 500);

        CorrelationId::within(self::ID, fn () => $gateway->getStock([1]));
        $gateway->getStock([1]);

        $this->assertSame([CorrelationId::GRPC_METADATA => [self::ID]], $stub->calls[0]['metadata']);
        $this->assertSame([], $stub->calls[1]['metadata'], 'No id, no metadata.');
    }

    public function test_the_rabbitmq_message_carries_the_id_as_its_correlation_id_property(): void
    {
        $message = (new OutboxMessage())->forceFill([
            'message_id' => 'm-1', 'type' => 'order.created', 'aggregate_type' => 'order', 'aggregate_id' => '1',
            'payload' => ['event_id' => 'm-1', 'correlation_id' => self::ID],
        ]);
        $toAmqp = new ReflectionMethod(RabbitMqOutboxPublisher::class, 'toAmqp');

        $amqp = $toAmqp->invoke(app(RabbitMqOutboxPublisher::class), $message);

        $this->assertSame(self::ID, $amqp->get('correlation_id'));
    }

    public function test_the_worker_logs_under_the_message_id_and_does_not_keep_it_for_the_next_message(): void
    {
        config(['messaging.topology.order_created_email.worker_action' => 'email', 'messaging.topology.order_created_email.min_interval_ms' => 0]);
        $channel = Mockery::mock(AMQPChannel::class);
        $channel->shouldReceive('basic_reject')->once();

        $seen = null;
        Log::shouldReceive('channel')->with('order_email_worker')->andReturnSelf();
        Log::shouldReceive('error')->once()->andReturnUsing(function () use (&$seen) {
            $seen = CorrelationId::current();
        });

        CorrelationId::set('previous-id-1');
        $message = new AMQPMessage('not json', ['message_id' => 'm-1', 'correlation_id' => self::ID]);
        $message->setChannel($channel);
        $message->setDeliveryTag(1);

        app(OrderCreatedEmailConsumer::class)->handle($message);

        $this->assertSame(self::ID, $seen);
        $this->assertSame('previous-id-1', CorrelationId::current());
    }
}
