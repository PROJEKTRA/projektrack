<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Http;

use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Licensing\Contracts\MerchantOfRecord;
use Modules\Licensing\Domain\Checkouts;
use Modules\Licensing\Domain\InvalidMessage;
use Modules\Licensing\Domain\LicenseOrder;
use Modules\Licensing\Domain\LicensePlan;
use Modules\Licensing\Domain\ProviderUnavailable;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a license is bought without an account (PRD-LIC-09): the order, the
 * page of the buyer and the messages of the merchant of record. Nothing of it
 * exists while no plan is sold online.
 */
class CheckoutController extends Controller
{
    private const int MAX_BYTES = 262144;

    public function create(Request $request, Checkouts $checkouts): Response
    {
        $plans = $checkouts->plans();
        abort_if($plans->isEmpty(), 404);
        // Installations link here with their id and address; only well-formed values are taken over.
        $instance = $request->query('instance');
        $domain = $request->query('domain');

        return $this->page($request, [
            'plans' => $plans->map(fn (LicensePlan $plan): array => [...$plan->only(['id', 'name', 'term_months', 'currency']), 'full' => Amount::line('1', $plan->full_price, $plan->currency), 'light' => Amount::line('1', $plan->light_price, $plan->currency)])->all(),
            'instance' => is_string($instance) && preg_match('/^inst_[0-9A-Z]{26}$/D', $instance) === 1 ? $instance : '',
            'domain' => is_string($domain) && preg_match('/^[a-z0-9.-]{1,253}$/D', $domain) === 1 ? $domain : '',
            'state' => null, 'license' => null,
        ]);
    }

    public function store(Request $request, Checkouts $checkouts): Response
    {
        $plans = $checkouts->plans();
        abort_if($plans->isEmpty(), 404);
        $request->validate([
            'plan_id' => ['required', 'string', Rule::in($plans->pluck('id')->all())],
            'full_seats' => ['required', 'integer', 'between:1,10000'], 'light_seats' => ['required', 'integer', 'between:0,10000'],
            ...OrderController::customer(),
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
        ]);
        $text = fn (string $key): string => $request->string($key)->toString();
        try {
            $url = $checkouts->start(
                $plans->firstOrFail('id', $text('plan_id')),
                ['full_seats' => $request->integer('full_seats'), 'light_seats' => $request->integer('light_seats'), 'instance_id' => $text('instance_id'), 'domain' => $text('domain'), 'customer_name' => $text('customer_name'), 'email' => $text('email')],
                App::getLocale(),
                fn (string $secret): string => route('licensing.buy.show', $secret),
            );
        } catch (ProviderUnavailable) {
            throw ValidationException::withMessages(['plan_id' => __('licensing:buy.unavailable')]);
        }

        return Inertia::location($url);
    }

    public function show(Request $request, string $secret, Checkouts $checkouts): Response
    {
        $checkout = $checkouts->find($secret) ?? abort(404);
        $order = $checkout->license_order_id === null ? null : LicenseOrder::query()->find($checkout->license_order_id);
        $ready = $order !== null && $order->status === 'active' && $order->token !== null;

        return $this->page($request, [
            'plans' => [], 'instance' => $checkout->instance_id, 'domain' => $checkout->domain,
            'state' => match (true) {
                $order === null => 'waiting',
                $ready => 'ready',
                $order->status === 'paid' => 'paid',
                default => 'checking',
            },
            'license' => $ready ? $order->token : null,
        ]);
    }

    public function message(Request $request, MerchantOfRecord $provider, Checkouts $checkouts): Response
    {
        abort_unless($provider->configured(), 404);
        abort_if(strlen($request->getContent()) > self::MAX_BYTES, 413);
        try {
            $message = $provider->read($request);
        } catch (InvalidMessage) {
            abort(403);
        }

        return response('', $message === null || $checkouts->take($message) ? 202 : 409);
    }

    /** @param array<string, mixed> $props */
    private function page(Request $request, array $props): Response
    {
        // A guest has no texts of modules: every word comes with the page.
        $words = [];
        foreach (['title', 'intro', 'plan', 'price', 'full', 'light', 'instance', 'instance_help', 'domain', 'customer', 'email', 'email_help', 'submit', 'state_waiting', 'state_paid', 'state_checking', 'state_ready', 'license', 'install'] as $key) {
            $text = __("licensing:buy.{$key}");
            $words[$key] = is_string($text) ? $text : '';
        }
        $response = Inertia::render('Licensing::Shared', [...$props, 'words' => $words])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
