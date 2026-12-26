<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Support\PlainProp;
use Illuminate\Http\Request;
use Inertia\PropsResolver;
use Tests\TestCase;

uses(TestCase::class);

it('gives a page the same as the plain array, without a look at every value of it', function () {
    $rows = [['id' => 'a', 'labels' => [], 'of' => (object) [], 'days' => ['x' => 1, 'y' => null]], ['id' => 'b', 'done' => false]];
    $seen = 0;
    $resolver = new class(Request::create('/'), 'Page', $seen) extends PropsResolver
    {
        public function __construct(Request $request, string $component, private int &$seen)
        {
            parent::__construct($request, $component);
        }

        protected function resolveValue(mixed $value, string $path, array $siblings): mixed
        {
            $this->seen++;

            return parent::resolveValue($value, $path, $siblings);
        }
    };
    [$page] = $resolver->resolve([], ['rows' => new PlainProp($rows), 'none' => new PlainProp([])]);

    expect(json_encode($page))->toBe(json_encode(['rows' => $rows, 'none' => []]))->and($seen)->toBe(2);
});
