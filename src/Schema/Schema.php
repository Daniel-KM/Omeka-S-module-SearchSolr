<?php declare(strict_types=1);

namespace SearchSolr\Schema;

use Common\Stdlib\PsrMessage;
use Solarium\Exception\HttpException as SolariumException;

/**
 * @todo Replace by the solarium schema.
 */
class Schema
{
    /**
     * Seconds to wait for the schema of the core.
     */
    const TIMEOUT = 10;

    /**
     * @var string
     */
    protected $schemaUrl;

    /**
     * @var array
     */
    protected $schema;

    /**
     * @var array
     */
    protected $fieldsByName;

    /**
     * @var array
     */
    protected $dynamicFieldsMap;

    /**
     * @var array
     */
    protected $typesByName;

    /**
     * @var array
     */
    protected $fields = [];

    /**
     * @var array|null
     */
    protected $dynamicFieldsMapBy;

    public function __construct(string $schemaUrl)
    {
        $this->schemaUrl = $schemaUrl;
    }

    /**
     * Get the Solr core schema.
     *
     * There is no method in php-solr to get the schema, so do request via http/https.
     *
     * @todo Use Solarium to get schema.
     *
     * @throws \Solarium\Exception\HttpException
     * @return array
     */
    public function getSchema(): array
    {
        if (!isset($this->schema)) {
            // Without an explicit timeout, an unavailable Solr would block the
            // page until "default_socket_timeout" (60s by default), and the
            // schema is read by many admin pages.
            $context = stream_context_create([
                'http' => [
                    'timeout' => self::TIMEOUT,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $contents = @file_get_contents($this->schemaUrl, false, $context);

            // Retry with curl only when the function is disabled: else the
            // two timeouts would add up on an unavailable Solr.
            $isRemoteDisabled = !function_exists('file_get_contents')
                || !filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
            if ($contents === false && $isRemoteDisabled) {
                if (function_exists('curl_init')) {
                    $curl = curl_init();
                    curl_setopt_array($curl, [
                        CURLOPT_RETURNTRANSFER => 1,
                        CURLOPT_URL => $this->schemaUrl,
                        CURLOPT_USERAGENT => 'curl/' . curl_version()['version'],
                        CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
                        CURLOPT_TIMEOUT => self::TIMEOUT,
                        CURLOPT_SSL_VERIFYPEER => false,
                    ]);
                    $contents = curl_exec($curl);
                    curl_close($curl);
                }
            }

            if ($contents === false) {
                // Remove the credentials of the url for the logs.
                $parsed = parse_url($this->schemaUrl);
                $credentials = isset($parsed['username']) ? substr($parsed['username'], 0, 1) . '***:***@' : '';
                $url = $parsed['scheme'] . '://' . $credentials . $parsed['host'] . ':' . $parsed['port'] . $parsed['path'];
                if ($credentials) {
                    $message = new PsrMessage(
                        'Solr core is not available. Check config or certificate to get Solr core schema {url}.', // @translate
                        ['url' => $url]
                    );
                } else {
                    $message = new PsrMessage(
                        'Solr core is not available. Check config to get Solr core schema {url}.', // @translate
                        ['url' => $url]
                    );
                }
                throw new SolariumException((string) $message);
            }

            $response = json_decode($contents, true);
            if (!is_array($response)) {
                // Remove the credentials of the url for the logs.
                $parsed = parse_url($this->schemaUrl);
                $credentials = isset($parsed['username']) ? substr($parsed['username'], 0, 1) . '***:***@' : '';
                $url = $parsed['scheme'] . '://' . $credentials . $parsed['host'] . ':' . $parsed['port'] . $parsed['path'];
                $message = new PsrMessage(
                    'Response is not valid. Check output of {url}, that should be valid json data.', // @translate
                    ['url' => $url]
                );
                throw new SolariumException((string) $message);
            }

            if (empty($response['schema'])) {
                // Remove the credentials of the url for the logs.
                $parsed = parse_url($this->schemaUrl);
                $credentials = isset($parsed['username']) ? substr($parsed['username'], 0, 1) . '***:***@' : '';
                $url = $parsed['scheme'] . '://' . $credentials . $parsed['host'] . ':' . $parsed['port'] . $parsed['path'];
                $error = $response['error']['msg'] ?? null;
                $message = is_string($error) && $error !== ''
                    ? new PsrMessage(
                        'Solr returned an error for {url}: {error}', // @translate
                        ['url' => $url, 'error' => $error]
                    )
                    : new PsrMessage(
                        'Response is not valid. Check output of {url}, that should be a json with a key "schema".', // @translate
                        ['url' => $url]
                    );
                throw new SolariumException((string) $message);
            }

            $this->setSchema($response['schema']);
        }

        return $this->schema;
    }

    public function setSchema(array $schema): Schema
    {
        $this->schema = $schema;
        return $this;
    }

    public function getField(string $name): ?Field
    {
        // Fill fields only when needed.
        if (!array_key_exists($name, $this->fields)) {
            $field = $this->getFieldsByName()[$name]
                ?? $this->getDynamicFieldFor($name);
            if ($field) {
                $type = $this->getType($field['type']) ?? [];
                $field = new Field($name, $field, $type);
            }
            $this->fields[$name] = $field;
        }
        return $this->fields[$name];
    }

    public function getFieldsByName(): array
    {
        if (!isset($this->fieldsByName)) {
            $this->fieldsByName = [];
            try {
                $schema = $this->getSchema();
            } catch (\Throwable $e) {
                return [];
            }
            foreach ($schema['fields'] as $field) {
                $this->fieldsByName[$field['name']] = $field;
            }
        }
        return $this->fieldsByName;
    }

    public function getDynamicFieldFor(string $name): ?array
    {
        $map = $this->getDynamicFieldsMap();

        $firstChar = $name[0];
        if (isset($map['prefix'][$firstChar])) {
            foreach ($map['prefix'][$firstChar] as $field) {
                $prefix = substr($field['name'], 0, strlen($field['name']) - 1);
                if (0 === substr_compare($name, $prefix, 0, strlen($prefix))) {
                    return $field;
                }
            }
        }

        $lastChar = $name[strlen($name) - 1];
        if (isset($map['suffix'][$lastChar])) {
            foreach ($map['suffix'][$lastChar] as $field) {
                $suffix = substr($field['name'], 1);
                $suffixLen = strlen($suffix);
                $offset = strlen($name) - $suffixLen;
                if ($offset <= 0) {
                    continue;
                }
                if (0 === substr_compare($name, $suffix, $offset, $suffixLen)) {
                    return $field;
                }
            }
        }
        return null;
    }

    public function getDynamicFieldsMap(): array
    {
        if (!isset($this->dynamicFieldsMap)) {
            $this->dynamicFieldsMap = [];
            try {
                $schema = $this->getSchema();
            } catch (\Throwable $e) {
                return [];
            }
            foreach ($schema['dynamicFields'] as $field) {
                $name = $field['name'];
                $char = $name[0];
                if ($char === '*') {
                    $char = $name[strlen($name) - 1];
                    $key = 'suffix';
                } else {
                    $key = 'prefix';
                }
                $this->dynamicFieldsMap[$key][$char][] = $field;
            }
        }
        return $this->dynamicFieldsMap;
    }

    /**
     * @param string $fieldNameType "prefix", "suffix", or all fields.
     */
    public function getDynamicFieldsMapByMainPart(?string $fieldNameType = null): array
    {
        if (!isset($this->dynamicFieldsMapBy)) {
            try {
                $schema = $this->getSchema();
            } catch (\Throwable $e) {
                return [];
            }
            $this->dynamicFieldsMapBy = [];
            foreach ($schema['dynamicFields'] as $field) {
                $name = $field['name'];
                $isSuffix = $name[0] === '*';
                $field['is_suffix'] = $isSuffix;
                $this->dynamicFieldsMapBy[$isSuffix ? mb_substr($name, 1) : mb_substr($name, 0, -1)] = $field;
            }
        }
        $dynamicFieldsMapBy = $this->dynamicFieldsMapBy;

        switch ($fieldNameType) {
            default:
                return $dynamicFieldsMapBy;
            case 'prefix':
                return array_filter($dynamicFieldsMapBy, fn ($v) => !$v['is_suffix']);
            case 'suffix':
                return array_filter($dynamicFieldsMapBy, fn ($v) => $v['is_suffix']);
        }
    }

    public function getType(string $name): ?array
    {
        return $this->getTypesByName()[$name] ?? null;
    }

    public function getTypesByName(): array
    {
        if (!isset($this->typesByName)) {
            $this->typesByName = [];
            try {
                $schema = $this->getSchema();
            } catch (\Throwable $e) {
                return [];
            }
            foreach ($schema['fieldTypes'] as $type) {
                $this->typesByName[$type['name']] = $type;
            }
        }
        return $this->typesByName;
    }

    /**
     * Check if the config has a default field to query (catchall), else nothing
     * will be returned in a standard query.
     *
     * @todo Currently, the check is done on the catchall copy field, but the default field may be set somewhere else in the config.
     *
     * @link https://forum.omeka.org/t/search-field-doesnt-return-results-with-solr/11650/12
     * @link https://lucene.apache.org/solr/guide/solr-tutorial.html#create-a-catchall-copy-field
     */
    public function checkDefaultField(): bool
    {
        $hasDefaultField = false;
        $solrSchema = $this->getSchema();
        $fieldsList = $this->getFieldsByName();
        if (!empty($fieldsList['_text_']['indexed']) && !empty($solrSchema['copyFields'])) {
            foreach ($solrSchema['copyFields'] as $copyField) {
                // The source is "*", or the public fields only when the private
                // values are separated.
                if ($copyField['dest'] === '_text_') {
                    $hasDefaultField = true;
                    break;
                }
            }
        }
        return $hasDefaultField;
    }
}
