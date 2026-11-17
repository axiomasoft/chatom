<?php

declare(strict_types=1);

namespace Chatom\Forum\Configuration;

use Chatom\Members\Enums\MemberRole;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Closed-schema configuration object for `config('chatom-forum')`.
 */
#[Api(since: '1.0')]
final readonly class ForumOptions implements OptionsFactory
{
    /** @var list<string> */
    public const array ALLOWED_KEYS = [
        'http',
        'space',
        'connection',
        'models',
        'features',
        'channel_type',
        'creator_role',
        'forum_mode',
        'forum_modes',
        'moderation',
    ];

    /** @var list<string> */
    private const array HTTP_KEYS = ['profile'];

    /** @var list<string> */
    private const array MODERATION_KEYS = ['default_trust_level', 'content_limits'];

    /** @var list<string> */
    private const array CONTENT_LIMIT_KEYS = ['below_trust_level', 'max_links', 'max_mentions'];

    /** @var list<string> */
    private const array VALID_FORUM_MODES = ['flat', 'flat_with_reply_refs'];

    /**
     * @param  list<string>  $forumModes
     * @param  array<string, string>  $models
     * @param  array<string, bool>  $features
     */
    public function __construct(
        public string $httpProfile,
        public string $space,
        public ?string $connection,
        public array $models,
        public array $features,
        public string $channelType,
        public string $creatorRole,
        public string $forumMode,
        public array $forumModes,
        public int $defaultTrustLevel,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromArray(array $config, string $path = 'chatom-forum'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::ALLOWED_KEYS, $path);

        $httpProfile = 'standard-ui';
        if (array_key_exists('http', $config)) {
            if (! is_array($config['http'])) {
                $validator->add($path.'.http', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['http'], self::HTTP_KEYS, $path.'.http');

                if (array_key_exists('profile', $config['http'])) {
                    $raw = $config['http']['profile'];
                    if (! is_string($raw) || ! in_array($raw, ['standard-ui', 'headless'], true)) {
                        $validator->add($path.'.http.profile', 'must be one of: standard-ui, headless');
                    } else {
                        $httpProfile = $raw;
                    }
                }
            }
        }

        $space = 'forum';
        if (array_key_exists('space', $config)) {
            $raw = $config['space'];
            if (! is_string($raw) || preg_match('/^[a-z][a-z0-9_]*$/', $raw) !== 1 || $raw === 'default') {
                $validator->add($path.'.space', 'must be a dedicated snake_case space name other than default');
            } else {
                $space = $raw;
            }
        }

        $connection = null;
        if (array_key_exists('connection', $config) && $config['connection'] !== null) {
            if (! is_string($config['connection']) || trim($config['connection']) === '') {
                $validator->add($path.'.connection', 'must be null or a non-empty string');
            } else {
                $connection = $config['connection'];
            }
        }

        $models = [];
        if (array_key_exists('models', $config)) {
            if (! is_array($config['models'])) {
                $validator->add($path.'.models', 'must be a map of entity key to Eloquent Model class');
            } else {
                foreach ($config['models'] as $entity => $class) {
                    if (! is_string($entity) || ! is_string($class) || ! is_a($class, Model::class, true)) {
                        $validator->add($path.'.models.'.$entity, 'must name an Eloquent Model class');
                    } else {
                        $models[$entity] = $class;
                    }
                }
            }
        }

        $features = [];
        if (array_key_exists('features', $config)) {
            if (! is_array($config['features'])) {
                $validator->add($path.'.features', 'must be a map of feature name to boolean');
            } else {
                foreach ($config['features'] as $feature => $enabled) {
                    if (! is_string($feature) || $feature === '' || ! is_bool($enabled)) {
                        $validator->add($path.'.features.'.$feature, 'must map feature names to booleans');
                    } else {
                        $features[$feature] = $enabled;
                    }
                }
            }
        }

        $channelType = 'forum_topic';
        if (array_key_exists('channel_type', $config)) {
            $raw = $config['channel_type'];
            if (! is_string($raw) || trim($raw) === '') {
                $validator->add($path.'.channel_type', 'must be a non-empty string');
            } else {
                $channelType = $raw;
            }
        }

        $creatorRole = 'member';
        $validRoles = array_column(MemberRole::cases(), 'value');
        if (array_key_exists('creator_role', $config)) {
            $raw = $config['creator_role'];
            if (! is_string($raw) || ! in_array($raw, $validRoles, true)) {
                $validator->add($path.'.creator_role', 'must be a valid MemberRole');
            } else {
                $creatorRole = $raw;
            }
        }

        $forumModes = self::VALID_FORUM_MODES;
        if (array_key_exists('forum_modes', $config)) {
            if (! is_array($config['forum_modes']) || $config['forum_modes'] === []) {
                $validator->add($path.'.forum_modes', 'must be a non-empty list of valid forum modes');
            } else {
                $parsedModes = [];
                foreach ($config['forum_modes'] as $index => $mode) {
                    if (! is_string($mode) || ! in_array($mode, self::VALID_FORUM_MODES, true)) {
                        $validator->add($path.'.forum_modes.'.$index, 'must be one of: flat, flat_with_reply_refs');
                    } else {
                        $parsedModes[] = $mode;
                    }
                }
                if ($parsedModes !== []) {
                    $forumModes = $parsedModes;
                }
            }
        }

        $forumMode = 'flat';
        if (array_key_exists('forum_mode', $config)) {
            $raw = $config['forum_mode'];
            if (! is_string($raw) || ! in_array($raw, $forumModes, true)) {
                $validator->add($path.'.forum_mode', 'must be included in forum_modes');
            } else {
                $forumMode = $raw;
            }
        }

        $defaultTrustLevel = 100;
        if (array_key_exists('moderation', $config)) {
            if (! is_array($config['moderation'])) {
                $validator->add($path.'.moderation', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['moderation'], self::MODERATION_KEYS, $path.'.moderation');

                if (array_key_exists('default_trust_level', $config['moderation'])) {
                    $raw = $config['moderation']['default_trust_level'];
                    if (! is_int($raw) || $raw < 0 || $raw > 1000) {
                        $validator->add($path.'.moderation.default_trust_level', 'must be an integer between 0 and 1000');
                    } else {
                        $defaultTrustLevel = $raw;
                    }
                }

                if (array_key_exists('content_limits', $config['moderation'])) {
                    $limits = $config['moderation']['content_limits'];
                    if (! is_array($limits)) {
                        $validator->add($path.'.moderation.content_limits', 'must be an array');
                    } else {
                        $validator->rejectUnknownKeys($limits, self::CONTENT_LIMIT_KEYS, $path.'.moderation.content_limits');

                        foreach (['below_trust_level' => false, 'max_links' => true, 'max_mentions' => true] as $key => $nullable) {
                            if (! array_key_exists($key, $limits)) {
                                continue;
                            }
                            $raw = $limits[$key];
                            if ($raw === null && $nullable) {
                                continue;
                            }
                            if (! is_int($raw) || $raw < 0 || $raw > 1000) {
                                $validator->add($path.'.moderation.content_limits.'.$key, 'must be an integer between 0 and 1000');
                            }
                        }
                    }
                }
            }
        }

        $validator->failIfAny();

        return new self(
            httpProfile: $httpProfile,
            space: $space,
            connection: $connection,
            models: $models,
            features: $features,
            channelType: $channelType,
            creatorRole: $creatorRole,
            forumMode: $forumMode,
            forumModes: $forumModes,
            defaultTrustLevel: $defaultTrustLevel,
        );
    }
}
