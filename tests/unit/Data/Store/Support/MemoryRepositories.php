<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support;

use AsiaDevTeam\LandingBuilder\Data\LandingRepository;
use AsiaDevTeam\LandingBuilder\Data\ProjectRepository;
use AsiaDevTeam\LandingBuilder\Data\TemplateRepository;

/** Репозитории модуля data в памяти (см. MemoryRepository); подгружаются через StoreTestCase. */
final class MemoryProjectRepository extends ProjectRepository
{
	use MemoryRepository;
}

final class MemoryLandingRepository extends LandingRepository
{
	use MemoryRepository;
}

final class MemoryTemplateRepository extends TemplateRepository
{
	use MemoryRepository;
}
