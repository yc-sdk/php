<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use YcSdk\CredentialsProvider;
use YcSdk\Sdk;

/** @internal */
interface Bindable
{
    /** Returns a new copy bound to the SDK. */
    public function bind(Sdk $sdk): CredentialsProvider;
}
