<?php

namespace App\Contracts;

interface FirebaseAccessTokenProvider
{
    public function getAccessToken(): string;
}
