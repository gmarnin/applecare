<?php

// Database seeder
// Please visit https://github.com/fzaninotto/Faker for more options

/** @var \Illuminate\Database\Eloquent\Factory $factory */
$factory->define(Applecare_model::class, function (Faker\Generator $faker) {

    return [
        'id' => $faker->unique()->bothify('H2WH10K#####'),
        'serial_number' => $faker->bothify('C02C#######'),
        'model' => $faker->randomElement(['MacBook Pro', 'iMac', 'Mac mini', 'iPad Pro']),
        'part_number' => $faker->bothify('Z1K#'),
        'product_family' => $faker->randomElement(['Mac', 'iPad']),
        'product_type' => $faker->randomElement(['MacBook Pro', 'MacBook Air', 'iMac', 'Mac mini', 'Mac Studio', 'iPad Pro']),
        'color' => $faker->randomElement(['Space Gray', 'Silver', 'Gold']),
        'device_capacity' => $faker->randomElement(['256GB', '512GB', '1TB']),
        'device_assignment_status' => $faker->randomElement(['ASSIGNED', 'UNASSIGNED']),
        'mdm_server' => $faker->optional(0.7)->randomElement(['Mosyle', 'Jamf', 'Intune', '']),
        'purchase_source_type' => $faker->randomElement(['RESELLER', 'DIRECT']),
        // Demo-only IDs (not real ABM reseller codes from applecare_resellers.yml)
        'purchase_source_id' => $faker->randomElement(['DEMO01', 'EXAMPLE', 'TESTRESELLER']),
        'order_number' => $faker->bothify('ORDER-####'),
        'order_date' => $faker->dateTime(),
        'added_to_org_date' => $faker->dateTime(),
        'released_from_org_date' => null,
        'wifi_mac_address' => sprintf('02:%02x:%02x:%02x:%02x:%02x', $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255)),
        'ethernet_mac_address' => sprintf('02:%02x:%02x:%02x:%02x:%02x', $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255)),
        'bluetooth_mac_address' => sprintf('02:%02x:%02x:%02x:%02x:%02x', $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255), $faker->numberBetween(0,255)),
        'status' => $faker->randomElement(['ACTIVE', 'INACTIVE']),
        'paymentType' => $faker->randomElement(['PAID_UP_FRONT', 'SUBSCRIPTION', 'NONE']),
        'description' => 'Demo AppleCare coverage',
        'startDateTime' => $faker->dateTime(),
        'endDateTime' => $faker->dateTime(),
        'isRenewable' => $faker->boolean(),
        'isCanceled' => $faker->boolean(),
        'contractCancelDateTime' => null,
        'agreementNumber' => $faker->bothify('AGREEMENT-####'),
        'last_updated' => $faker->unixTime(),
        'last_fetched' => $faker->unixTime(),
        'sync_in_progress' => 0,
        'is_primary' => $faker->boolean(80) ? 1 : 0,
        'coverage_status' => $faker->randomElement(['covered', 'expired', 'expiring_soon', 'none']),
    ];
});
