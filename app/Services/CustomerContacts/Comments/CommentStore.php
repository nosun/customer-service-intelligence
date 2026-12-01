<?php

namespace App\Services\CustomerContacts\Comments;

use App\Services\CustomerContacts\FirstContactStore;

class CommentStore extends FirstContactStore
{
    public function directory(): string
    {
        return (string) config('order_comments.directory');
    }
}
