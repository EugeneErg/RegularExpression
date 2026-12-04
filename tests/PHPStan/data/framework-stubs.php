<?php

declare(strict_types=1);

namespace Illuminate\Routing {
    class Route
    {
        /**
         * @param array<string, string>|string $name
         */
        public function where(array|string $name, string|null $expression = null): static
        {
            return $this;
        }
    }
}

namespace Illuminate\Support\Facades {
    class Route
    {
        public static function pattern(string $key, string $pattern): void
        {
        }
    }
}

namespace Symfony\Component\Validator\Constraints {
    #[\Attribute]
    class Regex
    {
        public function __construct(public string|null $pattern = null, public bool $match = true)
        {
        }
    }
}

namespace Symfony\Component\Routing\Attribute {
    #[\Attribute]
    class Route
    {
        /**
         * @param array<string, string> $requirements
         */
        public function __construct(public string|null $path = null, public string|null $name = null, public array $requirements = [])
        {
        }
    }
}
