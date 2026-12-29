<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Http\Middleware\Authenticate;

/**
 * Reemplaza al "jwt.auth" del paquete, que no mira de quién es el token: el
 * de un cliente de la web entraba al panel como el usuario con el mismo id.
 */
class AuthenticateAdmin extends Authenticate
{
    public function authenticate(Request $request)
    {
        $this->checkForToken($request);

        try {
            $isUserToken = $this->auth->parseToken()->checkSubjectModel(User::class);
        } catch (JWTException $e) {
            throw new UnauthorizedHttpException('jwt-auth', $e->getMessage(), $e, $e->getCode());
        }

        if (!$isUserToken) {
            throw new UnauthorizedHttpException('jwt-auth', 'Token inválido');
        }

        parent::authenticate($request);
    }
}
