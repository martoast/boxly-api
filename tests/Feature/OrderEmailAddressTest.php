<?php

namespace Tests\Feature;

use App\Mail\OrderStatusChanged;
use App\Mail\PaymentReceived;
use App\Models\Order;
use App\Services\BoxInvoicer;
use Tests\TestCase;

/** The emails show the same address as the label: the written one, when there is one. */
class OrderEmailAddressTest extends TestCase
{
    private function address(string $mail, array $address): string
    {
        $order = new Order();
        $order->delivery_address = $address;
        $instance = (new \ReflectionClass($mail))->newInstanceWithoutConstructor();
        $instance->order = $order;

        return (new \ReflectionMethod($mail, 'formatDeliveryAddress'))->invoke($instance)['full_address'];
    }

    public function test_the_written_address_wins_over_the_separate_fields(): void
    {
        $fields = ['street' => 'Calle Vieja', 'exterior_number' => '10', 'colonia' => 'Centro', 'municipio' => 'Puebla', 'estado' => 'Puebla', 'postal_code' => '72000'];
        foreach ([OrderStatusChanged::class, PaymentReceived::class] as $mail) {
            $this->assertSame('Calle Nueva 20, Puebla', $this->address($mail, $fields + ['full_address' => 'Calle Nueva 20, Puebla']));
            $this->assertSame('Calle Vieja 10, Centro, Puebla, Puebla, C.P. 72000', $this->address($mail, $fields));
        }
    }

    public function test_a_box_product_without_a_type_still_has_a_size(): void
    {
        $this->assertSame('small', BoxInvoicer::boxSize((object) ['name' => 'Small Box', 'metadata' => (object) []]));
        $this->assertSame('large', BoxInvoicer::boxSize((object) ['name' => 'Caja', 'metadata' => (object) ['type' => 'large']]));
    }
}
