<?php

declare(strict_types=1);

namespace YcSdk\ApiSample;

final class Message
{
    /**
     * Generated from protobuf field <code>optional map<string, .a.B> items = 3 [json_name = "items"];</code>
     * @return array<string, object>
     */
    public function getItems()
    {
        return [];
    }

    /**
     * Generated from protobuf field <code>optional map<string, .a.B> items = 3 [json_name = "items"];</code>
     * @param array<string, object> $var
     * @return $this
     */
    public function setItems(array $var): static
    {
        return $this;
    }
}
