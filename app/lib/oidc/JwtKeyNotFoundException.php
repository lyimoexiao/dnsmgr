<?php

namespace app\lib\oidc;

/**
 * id_token 的 kid 在 JWKS 中不存在，通常表示 IdP 刚刚轮换了签名密钥。
 */
class JwtKeyNotFoundException extends \Exception
{
}
