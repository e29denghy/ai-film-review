<?php

namespace App\Review;

use Illuminate\Http\Request;

final class Input
{
    public static function only(Request $request, array $rules): array
    {
        abort_if(array_diff(array_keys($request->all()), array_keys($rules)), 422, '包含未允许字段');

        return $request->validate($rules);
    }

    public static function label(): array
    {
        return ['required', 'string', 'max:100', 'not_regex:~[/\\\\\x00-\x1f]|^(?:file:|[a-z]:)|\.(?:m(?:p4|ov|4v)|webm|mkv|avi)$~iu'];
    }
}
