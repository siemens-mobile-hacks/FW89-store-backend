<?php

declare(strict_types=1);

namespace Store;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/fw89-'.hash('xxh3', __DIR__).'-'.$this->environment;
    }
}
