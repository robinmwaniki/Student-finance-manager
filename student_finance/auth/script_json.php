<?php

/**
 * Encode data for direct embedding in an HTML script element.
 *
 * JSON_HEX_* prevents user-controlled strings from terminating the script
 * element or changing its HTML parsing context. Invalid UTF-8 is substituted
 * rather than producing an empty JavaScript expression.
 */
function finance_json_for_script(mixed $value): string
{
    return json_encode(
        $value,
        JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_THROW_ON_ERROR
    );
}
