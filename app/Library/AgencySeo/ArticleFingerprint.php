<?php

namespace App\Library\AgencySeo;

use App\Models\WebsiteArticle;

/** Everything about an article that publishing would put in front of visitors. A different value needs a new approval. */
final class ArticleFingerprint
{
    public static function of(WebsiteArticle $article): string
    {
        $attributes = array_diff_key($article->getAttributes(), array_flip(['created_at', 'updated_at', 'updated_by_user_id']));
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }
}
