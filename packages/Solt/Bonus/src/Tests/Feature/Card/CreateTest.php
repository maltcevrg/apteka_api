<?php

namespace Solt\Bonus\Tests\Feature\Card;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

class CreateTest extends TestCase
{

    use RefreshDatabase;

    /**
     * Store card test.
     *
     * @return void
     */
    public function test_card_creating()
    {
        Passport::actingAsClient(
            Client::factory()->create(),
            ['*']
        );

        $payload = [
            'short_code'        => '1234567890123',
            'firstname'         => 'Test',
            'lastname'          => 'Testov',
            'guid'              => 'guid-1',
            'name'              => 'Test',
            'birthdate'         => '04.07.1997',
            'phone'             => '+79998887766',
            'gender'            => '1',
            'newsletter_agree'  => '1',
            'status'            => '1'
        ];

        $this->postJson(route('api.bonus.card.store'), $payload)
            ->assertStatus(201)
            ->assertJsonStructure([
                'id',
                'short_code',
                'firstname',
                'name',
                'lastname',
                'birthdate',
                'email',
                'phone',
                'city',
                'gender',
                'newsletter_agree',
                'guid',
                'status'
            ]);
    }

    /**
     * Store card test wrong phone format.
     *
     * @return void
     */
    public function test_card_creating_wrong_phone_format()
    {
        Passport::actingAsClient(
            Client::factory()->create(),
            ['*']
        );

        $payload = [
            'short_code'        => '1234567890123',
            'firstname'         => 'Test',
            'lastname'          => 'Testov',
            'guid'              => 'guid-1',
            'name'              => 'Test',
            'birthdate'         => '04.07.1997',
            'phone'             => '79998887766',
            'gender'            => '1',
            'newsletter_agree'  => '1',
            'status'            => '1'
        ];

        $this->postJson(route('api.bonus.card.store'), $payload)
            ->assertStatus(422)
            ->assertJsonStructure([
                'errors' => [
                    'phone'
                ]
            ]);
    }

    /**
     * Store card test wrong phone format.
     *
     * @return void
     */
    public function test_card_creating_wrong_birthdate_format()
    {
        Passport::actingAsClient(
            Client::factory()->create(),
            ['*']
        );

        $payload = [
            'short_code'        => '1234567890123',
            'firstname'         => 'Test',
            'lastname'          => 'Testov',
            'guid'              => 'guid-1',
            'name'              => 'Test',
            'birthdate'         => '04.07.199',
            'phone'             => '+79998887766',
            'gender'            => '1',
            'newsletter_agree'  => '1',
            'status'            => '1'
        ];

        $this->postJson(route('api.bonus.card.store'), $payload)
            ->assertStatus(422)
            ->assertJsonStructure([
                'errors' => [
                    'birthdate'
                ]
            ]);
    }

    /** 1С передаёт минимум: номер, фамилия, имя, guid, статус; остальное пусто или null. */
    public function test_card_creating_minimal_fields_with_nulls()
    {
        Passport::actingAsClient(Client::factory()->create(), ['*']);

        $payload = [
            'short_code' => 'DISN55071',
            'name'       => 'Попкова',
            'firstname'  => 'Светлана',
            'lastname'   => null,
            'birthdate'  => '',
            'phone'      => '',
            'guid'       => 'f3b1-1c',
            'status'     => 0,
        ];
        $this->postJson(route('api.bonus.card.store'), $payload)->assertStatus(201)
            ->assertJson(['short_code' => 'DISN55071', 'name' => 'Попкова', 'guid' => 'f3b1-1c', 'birthdate' => null, 'lastname' => null]);
        $this->assertDatabaseHas('cards', ['short_code' => 'DISN55071', 'lastname' => null, 'birthdate' => null, 'phone' => null, 'gender' => 0]);

        // без обязательных — отказ
        $this->postJson(route('api.bonus.card.store'), ['short_code' => 'DISN55072', 'firstname' => 'X', 'status' => 0])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'guid']);

        // обновление: пустое отчество и дата рождения принимаются
        $this->putJson(route('api.bonus.card.update', 'DISN55071'), ['short_code' => 'DISN55071', 'lastname' => '', 'birthdate' => null, 'city' => 'Омск'])
            ->assertStatus(200)->assertJson(['city' => 'Омск', 'birthdate' => null]);
        $this->getJson(route('api.bonus.card.get', 'DISN55071'))->assertStatus(200)->assertJson(['birthdate' => null]);
    }
}
