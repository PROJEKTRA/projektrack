<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\ModuleRegistry;
use Illuminate\Http\Request;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\Products;
use Symfony\Component\HttpFoundation\Response;

/** What customers see of ideas in the portal (S-2071). Taking back works always: without a license and for a closed product too. */
class IdeaOutsideController extends Screen
{
    #[ApiOperation(summary: 'Open a product for ideas in the portal of customers, or close it. Every customer with access reads its name and the ideas marked for outside; "votes" shows them the number of votes too. Closed, customers still read what they sent themselves.', scope: 'product:share', permission: 'product.ideas.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['open', 'votes'], 'properties' => ['open' => self::FLAG, 'votes' => self::FLAG]], tag: 'product')]
    public function portal(Request $request, string $product, Access $access, Products $products): Response
    {
        $user = $this->currentUser($request);
        $request->validate(['open' => ['required', 'boolean'], 'votes' => ['required', 'boolean']]);
        $products->portal($this->product($product, $request->boolean('open'), $access, $user), $request->boolean('open'), $request->boolean('votes'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Show an idea to every customer with access to the portal, by the "title" written for outside, with its state and answer; or take that back. Its text, its files and who asked are never shown to others.', scope: 'product:share', permission: 'product.ideas.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['outside'], 'properties' => ['outside' => self::FLAG, 'title' => [...self::NULLABLE, 'maxLength' => 200, 'description' => 'Needed to show it.']]], tag: 'product')]
    public function mark(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        $user = $this->currentUser($request);
        $request->validate(['outside' => ['required', 'boolean'], 'title' => ['nullable', 'required_if_accepted:outside', 'string', 'max:200']]);
        $model = $this->product($product, $request->boolean('outside'), $access, $user);
        $ideas->mark($model, $ideas->find($model, $idea), $request->boolean('outside') ? self::text($request, 'title') : null, $user);

        return $this->done(toast: 'product:toast.saved');
    }

    private function product(string $id, bool $shows, Access $access, User $user): Product
    {
        $model = $shows ? $access->changeable($id, $user, 'product.ideas.manage') : $access->product($id, $user, 'product.ideas.manage');
        abort_if($shows && ! app(EditionGate::class)->allows(app(ModuleRegistry::class)->get('product')->edition), 403);

        return $model;
    }
}
