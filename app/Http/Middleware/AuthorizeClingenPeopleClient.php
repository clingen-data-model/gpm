<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\Exceptions\AuthenticationException;
use Laravel\Passport\Exceptions\MissingScopeException;
use Laravel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeClingenPeopleClient extends EnsureClientIsResourceOwner
{
    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        $request->headers->set('Accept', 'application/json');
        return parent::handle($request, $next, ...$params)->header('Cache-Control', 'no-store, private');
    }

    protected function validateToken(Request $request): ScopeAuthorizable
    {
        // Passport can reuse a user's token. This endpoint must validate only the bearer token, including when a Sanctum user is already resolved.
        $tokenRequest = clone $request;
        $tokenRequest->setUserResolver(fn () => null);
        return parent::validateToken($tokenRequest);
    }

    protected function validate(ScopeAuthorizable $token, string ...$params): void
    {
        parent::validate($token, ...$params);
        if (! $token instanceof AccessToken) {
            throw new AuthenticationException;
        }

        // Passport's scope check accepts '*'; this API requires each configured scope to be explicitly present in the validated bearer token.
        foreach ($params as $scope) {
            if (! in_array($scope, $token->oauth_scopes, true)) {
                throw new MissingScopeException($scope);
            }
        }

        $client = Passport::client()->newQuery()->find($token->oauth_client_id);
        if (! $client || $client->revoked) {
            throw new AuthenticationException;
        }
    }
}
