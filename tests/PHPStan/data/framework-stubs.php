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

namespace EugeneErg\Assert {
    class Chain
    {
        public function regex(mixed $pattern): self
        {
            return $this;
        }
    }

    class Assert
    {
        public static function that(mixed $subject): Chain
        {
            return new Chain();
        }

        public static function key(int|string $key, int|string ...$path): Chain
        {
            return new Chain();
        }

        public static function regex(mixed $subject, mixed $pattern): object
        {
            return new \stdClass();
        }

        public static function ref(string $path): object
        {
            return new \stdClass();
        }
    }
}

namespace EugeneErg\Assert\Attributes {
    #[\Attribute]
    class Regex
    {
        public function __construct(public mixed $pattern)
        {
        }
    }
}
