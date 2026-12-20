<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media\Fixture;

/** WP_REST_Request с файлами multipart (у заглушки ядра нет get_file_params()). */
final class MediaRequest extends \WP_REST_Request
{
    /** @var array<string, array> */
    public array $files = [];

    public function get_file_params()
    {
        return $this->files;
    }
}
