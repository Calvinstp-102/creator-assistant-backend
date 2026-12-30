<?php

namespace App\Google;

use SensitiveParameter;

class TokenGoogle
{
    /**
     * @param  list<string>  $scope
     */
    public function __construct(
        #[SensitiveParameter] public readonly string $akses,
        #[SensitiveParameter] public readonly ?string $refresh,
        public readonly array $scope,
    ) {}
}
