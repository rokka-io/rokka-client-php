<?php

namespace Rokka\Client;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Rokka\Client\Core\DynamicMetadata\DynamicMetadataInterface;
use Rokka\Client\Core\OperationCollection;
use Rokka\Client\Core\SourceImage;
use Rokka\Client\Core\SourceImageAlias;
use Rokka\Client\Core\SourceImageCollection;
use Rokka\Client\Core\Stack;
use Rokka\Client\Core\StackCollection;
use Rokka\Client\Core\StackUri;

/**
 * Image client for the rokka.io service.
 *
 * All code examples assume you already have a Rokka Image Client in `$client` with:
 *
 * ```language-php
 * $client = \Rokka\Client\Factory::getImageClient('testorganization', 'apiKey');
 * ```
 */
class Image extends Base
{
    private const SOURCEIMAGE_RESOURCE = 'sourceimages';

    private const DYNAMIC_META_RESOURCE = 'meta/dynamic';

    private const USER_META_RESOURCE = 'meta/user';

    private const STACK_RESOURCE = 'stacks';

    private const OPERATIONS_RESOURCE = 'operations';

    private const ALIAS_RESOURCE = 'alias';

    /**
     * @var string|null the render base url like foo-org.rokka.io
     */
    private $renderBaseUrl;

    /**
     * Constructor.
     *
     * @param ClientInterface $client              Client instance
     * @param string          $defaultOrganization Default organization
     * @param string          $apiKey              API key
     * @param string|null     $apiToken            API Token
     */
    public function __construct(ClientInterface $client, $defaultOrganization, $apiKey, $apiToken = null)
    {
        parent::__construct($client, $defaultOrganization);

        if (null !== $apiKey) {
            $this->setCredentials($apiKey);
        }

        if (null !== $apiToken) {
            $this->setToken($apiToken);
        }
    }

    /**
     * Upload a source image.
     *
     * @param string     $contents     Image contents
     * @param string     $fileName     Image file name
     * @param string     $organization Optional organization
     * @param array|null $options      Options for creating the image (like meta_user and meta_dynamic)
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException If a meta_dynamic name contains other characters than [a-z0-9_]
     *
     * @return SourceImageCollection If no image contents are provided to be uploaded
     */
    public function uploadSourceImage($contents, $fileName, $organization = '', $options = null)
    {
        if (empty($contents)) {
            throw new \LogicException('You need to provide an image content to be uploaded');
        }
        $requestOptions = [[
            'name' => 'filedata',
            'contents' => $contents,
            'filename' => self::escapeMultipartFilename((string) $fileName),
        ]];

        return $this->uploadSourceImageInternal($organization, $options, $requestOptions);
    }

    /**
     * Upload a source image.
     *
     * @param string     $url          url to a remote image
     * @param string     $organization Optional organization
     * @param array|null $options      Options for creating the image (like meta_user and meta_dynamic)
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException If a meta_dynamic name contains other characters than [a-z0-9_]
     *
     * @return SourceImageCollection If no image contents are provided to be uploaded
     */
    public function uploadSourceImageByUrl($url, $organization = '', $options = null)
    {
        if (empty($url)) {
            throw new \LogicException('You need to provide an url to an image');
        }
        $requestOptions = [[
            'name' => 'url[0]',
            'contents' => $url,
        ]];

        return $this->uploadSourceImageInternal($organization, $options, $requestOptions);
    }

    /**
     * Delete a source image.
     *
     * @param string $hash         Hash of the image
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than image not found
     * @throws \Exception
     *
     * @return bool True if successful, false if image not found
     */
    public function deleteSourceImage($hash, $organization = '')
    {
        try {
            $response = $this->call('DELETE', implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($organization), $hash]));
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }

        return '204' == $response->getStatusCode();
    }

    /**
     * Restore a source image.
     *
     * @param string $hash         Hash of the image
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than image not found
     *
     * @return bool True if successful, false if image not found
     */
    public function restoreSourceImage($hash, $organization = '')
    {
        try {
            $response = $this->call('POST', implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($organization), $hash, 'restore']));
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }

        return '200' == $response->getStatusCode();
    }

    /**
     * Copy a source image to another org.
     *
     * Needs read permissions on the source organization and write permissions on the write organization.
     *
     * @param string $hash           Hash of the image
     * @param string $destinationOrg The destination organization
     * @param bool   $overwrite      If an existing image should be overwritten
     * @param string $sourceOrg      Optional source organization name
     *
     * @throws GuzzleException If the request fails for a different reason than image not found
     *
     * @return bool True if successful, false if source image not found
     */
    public function copySourceImage($hash, $destinationOrg, $overwrite = true, $sourceOrg = '')
    {
        try {
            $headers = ['Destination' => $destinationOrg];
            if (false === $overwrite) {
                $headers['Overwrite'] = 'F';
            }
            $response = $this->call('POST',
                implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($sourceOrg), $hash, 'copy']),
                ['headers' => $headers]
            );
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }
        $statusCode = $response->getStatusCode();

        return $statusCode >= 200 && $statusCode < 300;
    }

    /**
     * Copy multiple sources image to another org.
     *
     * Needs read permissions on the source organization and write permissions on the write organization.
     *
     * @param array  $hashes         Hashes of the images as array (max. 100)
     * @param string $destinationOrg The destination organization
     * @param bool   $overwrite      If an existing image should be overwritten
     * @param string $sourceOrg      Optional source organization name
     *
     * @throws GuzzleException   If the request fails for a different reason than image not found
     * @throws \RuntimeException
     *
     * @return array An array in the form of ['existing' => [...], 'created' => [..]] with all the hashes in it
     */
    public function copySourceImages($hashes, $destinationOrg, $overwrite = true, $sourceOrg = '')
    {
        try {
            $headers = ['Destination' => $destinationOrg];
            if (false === $overwrite) {
                $headers['Overwrite'] = 'F';
            }
            $response = $this->call('POST',
                implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($sourceOrg), 'copy']),
                ['headers' => $headers, 'json' => $hashes]
            );
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return ['existing' => [], 'created' => []];
            }

            throw $e;
        }

        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * Delete source images by binaryhash.
     *
     * Since the same binaryhash can have different images in rokka, this may delete more than one picture.
     *
     * @param string $binaryHash   Hash of the image
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than image not found
     * @throws \Exception
     *
     * @return bool True if successful, false if image not found
     */
    public function deleteSourceImagesWithBinaryHash($binaryHash, $organization = '')
    {
        try {
            $response = $this->call('DELETE', implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($organization)]), ['query' => ['binaryHash' => $binaryHash]]);
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }

        return '204' == $response->getStatusCode();
    }

    /**
     * Search and list source images.
     *
     * Sort direction can either be: "asc", "desc" (or the boolean TRUE value, treated as "asc")
     *
     * @param array           $search       The search query, as an associative array "field => value"
     * @param array           $sorts        The sorting parameters, as an associative array "field => sort-direction"
     * @param int|null        $limit        Optional limit
     * @param int|string|null $offset       Optional offset, either integer or the "Cursor" value
     * @param string          $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImageCollection
     */
    public function searchSourceImages($search = [], $sorts = [], $limit = null, $offset = null, $organization = '')
    {
        $options = ['query' => []];

        $sort = SearchHelper::buildSearchSortParameter($sorts);
        if (!empty($sort)) {
            $options['query']['sort'] = $sort;
        }

        if (\is_array($search) && !empty($search)) {
            foreach ($search as $field => $value) {
                if (!SearchHelper::validateFieldName((string) $field)) {
                    throw new \LogicException(\sprintf('Invalid field name "%s" as search field', $field));
                }

                $options['query'][$field] = $value;
            }
        }

        if (isset($limit)) {
            $options['query']['limit'] = $limit;
        }
        if (isset($offset)) {
            $options['query']['offset'] = $offset;
        }

        $contents = $this
          ->call('GET', self::SOURCEIMAGE_RESOURCE.'/'.$this->getOrganizationName($organization), $options)
          ->getBody()
          ->getContents();

        return SourceImageCollection::createFromJsonResponse($contents);
    }

    /**
     * List source images.
     *
     * @deprecated 2.0.0 Use Image::searchSourceImages()
     * @see Image::searchSourceImages()
     *
     * @param int|null        $limit        Optional limit
     * @param int|string|null $offset       Optional offset, either integer or the "Cursor" value
     * @param string          $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImageCollection
     */
    public function listSourceImages($limit = null, $offset = null, $organization = '')
    {
        return $this->searchSourceImages([], [], $limit, $offset, $organization);
    }

    /**
     * Load a source image's metadata from Rokka.
     *
     * @param string $hash         Hash of the image
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImage
     */
    public function getSourceImage($hash, $organization = '')
    {
        $path = self::SOURCEIMAGE_RESOURCE.'/'.$this->getOrganizationName($organization);

        $path .= '/'.$hash;

        $contents = $this
            ->call('GET', $path)
            ->getBody()
            ->getContents();

        return SourceImage::createFromJsonResponse($contents);
    }

    /**
     * Loads source images metadata from Rokka by binaryhash.
     *
     * Since the same binaryhash can have different images in rokka, this may return more than one picture.
     *
     * @param string $binaryHash   Hash of the image
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImageCollection
     */
    public function getSourceImagesWithBinaryHash($binaryHash, $organization = '')
    {
        $path = implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($organization), 'binaryhash', $binaryHash]);

        $contents = $this
            ->call('GET', $path)
            ->getBody()
            ->getContents();

        return SourceImageCollection::createFromJsonResponse($contents);
    }

    /**
     * Get a source image's binary contents from Rokka.
     *
     * @param string $hash         Hash of the image
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return string
     */
    public function getSourceImageContents($hash, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'download', ]
        );

        return $this
            ->call('GET', $path)
            ->getBody()
            ->getContents();
    }

    /**
     * Download multiple source images as a ZIP archive.
     *
     * The server enforces a maximum of 300 images per request. Use the same `$sorts` shape as
     * {@see Image::searchSourceImages()} (e.g. `['created' => 'desc']`).
     *
     * @param int|null        $limit        Optional limit (server max 300)
     * @param int|string|null $offset       Optional offset, either integer or the "Cursor" value
     * @param array           $sorts        Optional sort definition, e.g. ['created' => 'desc']
     * @param bool            $deleted      If true, returns the ZIP for deleted images
     * @param string          $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return string Raw ZIP file contents
     */
    public function downloadSourceImagesAsZip($limit = null, $offset = null, $sorts = [], $deleted = false, $organization = '')
    {
        $options = ['query' => []];

        $sort = SearchHelper::buildSearchSortParameter($sorts);
        if (!empty($sort)) {
            $options['query']['sort'] = $sort;
        }
        if (isset($limit)) {
            $options['query']['limit'] = $limit;
        }
        if (isset($offset)) {
            $options['query']['offset'] = $offset;
        }
        if ($deleted) {
            $options['query']['deleted'] = 'true';
        }

        $path = implode('/', [self::SOURCEIMAGE_RESOURCE, $this->getOrganizationName($organization), 'download']);

        return $this
            ->call('GET', $path, $options)
            ->getBody()
            ->getContents();
    }

    /**
     * List operations.
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return OperationCollection
     */
    public function listOperations()
    {
        $contents = $this
            ->call('GET', self::OPERATIONS_RESOURCE)
            ->getBody()
            ->getContents();

        return OperationCollection::createFromJsonResponse($contents);
    }

    /**
     * Create a stack.
     *
     * @deprecated 2.0.0 Use Image::saveStack() instead
     * @see Image::saveStack()
     *
     * @param string $stackName       Name of the stack
     * @param array  $stackOperations Stack operations
     * @param string $organization    Optional organization name
     * @param array  $stackOptions    Stack options
     * @param bool   $overwrite       If an existing stack should be overwritten
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return Stack
     */
    public function createStack(
        $stackName,
        array $stackOperations,
        $organization = '',
        array $stackOptions = [],
        $overwrite = false,
    ) {
        $stackData = [
            'operations' => $stackOperations,
            'options' => $stackOptions,
        ];
        $stack = Stack::createFromConfig($stackName, $stackData, $organization);

        return $this->saveStack($stack, ['overwrite' => $overwrite]);
    }

    /**
     * Save a stack on rokka.
     *
     * Example:
     * ```language-php
     * $stack = new Stack(null, 'teststack');
     * $stack->addStackOperation(new StackOperation('resize', ['width' => 200, 'height' => 200]));
     * $stack->addStackOperation(new StackOperation('rotate', ['angle' => 45]));
     * $stack->setStackOptions(['jpg.quality' => 80]);
     * $requestConfig = ['overwrite' => true];
     * $stack = $client->saveStack($stack, $requestConfig);
     * echo 'Created stack ' . $stack->getName() . PHP_EOL;
     * ```
     * The only requestConfig option currently can be
     * ['overwrite' => true|false] (false is the default)
     *
     * @since 1.1.0
     *
     * @param Stack $stack         the Stack object to be saved
     * @param array $requestConfig options for the request
     *
     * @throws GuzzleException
     * @throws \LogicException   when stack name is not set
     * @throws \RuntimeException
     *
     * @return Stack
     */
    public function saveStack(Stack $stack, array $requestConfig = [])
    {
        if (empty($stack->getName())) {
            throw new \LogicException('Stack has no name, please set one.');
        }
        if (empty($stack->getOrganization())) {
            $stack->setOrganization($this->defaultOrganization);
        }

        $queryString = [];
        if (isset($requestConfig['overwrite']) && true === $requestConfig['overwrite']) {
            $queryString['overwrite'] = 'true';
        }
        $contents = $this
            ->call(
                'PUT',
                implode('/', [self::STACK_RESOURCE, $stack->getOrganization(), $stack->getName()]),
                ['json' => $stack->getConfig(), 'query' => $queryString]
            )
            ->getBody()
            ->getContents();

        return Stack::createFromJsonResponse($contents);
    }

    /**
     * List stacks.
     *
     * ```language-php
     * use Rokka\Client\Core\Stack;
     * $client = \Rokka\Client\Factory::getImageClient('testorganization', 'apiKey');
     * $stacks = $client->listStacks();
     * foreach ($stacks as $stack) {
     *   echo 'Stack ' . $stack->getName() . PHP_EOL;
     * }
     * ```
     *
     * @param int|null $limit        Optional limit
     * @param int|null $offset       Optional offset
     * @param string   $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return StackCollection
     */
    public function listStacks($limit = null, $offset = null, $organization = '')
    {
        $options = [];

        if ($limit || $offset) {
            $options = ['query' => ['limit' => $limit, 'offset' => $offset]];
        }

        $contents = $this
            ->call('GET', self::STACK_RESOURCE.'/'.$this->getOrganizationName($organization), $options)
            ->getBody()
            ->getContents();

        return StackCollection::createFromJsonResponse($contents);
    }

    /**
     * Return a stack.
     *
     * @param string $stackName    Stack name
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return Stack
     */
    public function getStack($stackName, $organization = '')
    {
        $contents = $this
            ->call('GET', implode('/', [self::STACK_RESOURCE, $this->getOrganizationName($organization), $stackName]))
            ->getBody()
            ->getContents();

        return Stack::createFromJsonResponse($contents);
    }

    /**
     * Delete a stack.
     *
     * @param string $stackName    Delete the stack
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     *
     * @return bool True if successful
     */
    public function deleteStack($stackName, $organization = '')
    {
        $response = $this->call('DELETE', implode('/', [self::STACK_RESOURCE, $this->getOrganizationName($organization), $stackName]));

        return '204' == $response->getStatusCode();
    }

    /**
     * Purge a stack from the CDN cache.
     *
     * Pass `'*'` as the stack name to invalidate the entire organization's cache.
     * Limited to 10 invocations per hour. Larger orgs are blocked from using this — clear stack
     * names with `deleteStack`/`createStack` are the preferred approach.
     *
     * @param string $stackName    Stack name, or `'*'` for the whole organization
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than stack not found
     *
     * @return bool True on success, false if the stack was not found
     */
    public function deleteStackCache($stackName, $organization = '')
    {
        $path = implode('/', [self::STACK_RESOURCE, $this->getOrganizationName($organization), $stackName, 'cache']);

        try {
            $response = $this->call('DELETE', $path);
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }

        return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
    }

    /**
     * List the available stack options as a JSON schema document.
     *
     * Useful for introspecting what option keys, types, and defaults the Rokka API accepts on
     * stack creation. The response is the raw JSON schema as an associative array.
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return array<string, mixed>
     */
    public function listStackOptions()
    {
        $contents = $this
            ->call('GET', 'stackoptions')
            ->getBody()
            ->getContents();

        $decoded = json_decode($contents, true);
        if (!\is_array($decoded)) {
            return [];
        }

        return $decoded;
    }

    /**
     * Sign a render URL via the Rokka API.
     *
     * The same signing algorithm is available client-side via {@see UriHelper::signUrl()},
     * which is generally preferable since it requires no network round-trip. Use this method
     * when you want the API to sign with the organization's stored signing key rather than
     * supplying the key locally.
     *
     * @param string         $url           The URL to sign
     * @param string|null    $signKey       Optional signing key (server uses the org's first key if omitted)
     * @param \DateTime|null $until         Optional expiration date
     * @param int|null       $roundDateUpTo Optional rounding granularity in seconds (default 3600)
     * @param string         $organization  Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return array<string, mixed> Decoded response with `signed_url`, `original_url`, and optional `until`
     */
    public function signUrlOnServer($url, $signKey = null, ?\DateTime $until = null, $roundDateUpTo = null, $organization = '')
    {
        $query = ['url' => $url];
        if (null !== $signKey) {
            $query['key'] = $signKey;
        }
        if (null !== $until) {
            $query['until'] = $until->format('c');
        }
        if (null !== $roundDateUpTo) {
            $query['roundDateUpTo'] = $roundDateUpTo;
        }

        $path = implode('/', ['utils', $this->getOrganizationName($organization), 'sign_url']);
        $contents = $this
            ->call('POST', $path, ['query' => $query])
            ->getBody()
            ->getContents();

        $decoded = json_decode($contents, true);
        if (!\is_array($decoded)) {
            throw new \RuntimeException('Invalid response when signing URL: '.$contents);
        }

        return $decoded;
    }

    /**
     * Add the given DynamicMetadata to a SourceImage.
     * Returns the new Hash for the SourceImage, it could be the same as the input one if the operation
     * did not change it.
     *
     * Supported options:
     *  - `['deletePrevious' => true]` — deletes the previous image from rokka (but not the binary, since that's still used). If not set, the original image is kept in rokka.
     *  - `['keepHash' => true]` — **FOOTGUN.** Updates the metadata in place without changing the image hash. Downstream caches (CloudFront, memcached, browser) will keep serving stale renders until manually invalidated. Mutually exclusive with `deletePrevious`. When passing multiple metadata entries, all entries are written to the same (unchanged) hash.
     *
     * @param DynamicMetadataInterface|array $dynamicMetadata A Dynamic Metadata object, an array with all the needed info.
     *                                                        Or an array with more than one of those.
     * @param string                         $hash            The Image hash
     * @param string                         $organization    Optional organization name
     * @param array                          $options         Optional options
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return string|false
     */
    public function setDynamicMetadata($dynamicMetadata, $hash, $organization = '', $options = [])
    {
        if (!\is_array($dynamicMetadata)) {
            $dynamicMetadata = [$dynamicMetadata];
        }

        $count = 0;
        $response = null;
        foreach ($dynamicMetadata as $value => $data) {
            $callOptions = [];
            if ($data instanceof DynamicMetadataInterface) {
                $name = $data::getName();
                $callOptions['json'] = $data->getForJson();
            } else {
                $name = $value;
                $callOptions['json'] = $data;
            }

            $path = implode('/', [
                self::SOURCEIMAGE_RESOURCE,
                $this->getOrganizationName($organization),
                $hash,
                self::DYNAMIC_META_RESOURCE,
                $name,
            ]);

            $keepHash = isset($options['keepHash']) && $options['keepHash'];
            $deletePreviousRequested = isset($options['deletePrevious']) && $options['deletePrevious'];
            if ($keepHash && $deletePreviousRequested) {
                throw new \LogicException('keepHash and deletePrevious are mutually exclusive');
            }
            if ($keepHash) {
                // With keepHash the server returns the same hash, so no previous to clean up between iterations.
                $callOptions['query'] = ['keepHash' => 'true'];
            } elseif ($count > 0 || $deletePreviousRequested) {
                // delete the previous, if we're not on the first one anymore, or if we want to delete it.
                $callOptions['query'] = ['deletePrevious' => 'true'];
            }

            ++$count;
            $response = $this->call('PUT', $path, $callOptions);
            if (!($response->getStatusCode() >= 200 && $response->getStatusCode() < 300)) {
                throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
            }
            $hash = $this->extractHashFromLocationHeader($response->getHeader('Location'));
        }
        if ($response instanceof ResponseInterface) {
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                return $hash;
            }
            // Throw an exception to be handled by the caller.
            throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
        }

        throw new \LogicException('Something went wrong with the call/response to the rokka API', 0);
    }

    /**
     * (Un)sets protected status to a SourceImage.
     * Returns the new Hash for the SourceImage, it could be the same as the input one if the operation
     * did not change the protected status.
     *
     * The only option currently can be
     * ['deletePrevious' => true]
     *
     * which deletes the previous image from rokka (but not the binary, since that's still used)
     * If not set, the original image is kept in rokka.
     *
     * @param bool   $protected    set the image to protected or no
     *                             Or an array with more than one of those
     * @param string $hash         The Image hash
     * @param string $organization Optional organization name
     * @param array  $options      Optional options
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return string|false
     */
    public function setProtected($protected, $hash, $organization = '', $options = [])
    {
        $callOptions = [];
        $callOptions['json'] = $protected;

        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'options',
            'protected',
        ]);

        // delete the previous, if we're not on the first one anymore, or if we want to delete it.
        if (isset($options['deletePrevious']) && $options['deletePrevious']) {
            $callOptions['query'] = ['deletePrevious' => 'true'];
        }

        $response = $this->call('PUT', $path, $callOptions);
        if (!($response->getStatusCode() >= 200 && $response->getStatusCode() < 300)) {
            throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
        }

        return $this->extractHashFromLocationHeader($response->getHeader('Location'));
    }

    /**
     * (Un)sets locked status to a SourceImage.
     *
     * @param bool   $locked       set the image to locked or no
     *                             Or an array with more than one of those
     * @param string $hash         The Image hash
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     */
    public function setLocked($locked, $hash, $organization = ''): SourceImage
    {
        $callOptions = [];
        $callOptions['json'] = $locked;

        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'options',
            'locked',
        ]);

        $response = $this->call('PUT', $path, $callOptions);
        if (!($response->getStatusCode() >= 200 && $response->getStatusCode() < 300)) {
            throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
        }
        $content = $response->getBody()->getContents();

        return SourceImage::createFromJsonResponse($content);
    }

    /**
     * Rename a source image.
     *
     * @param string $name         The new image name
     * @param string $hash         The Image hash
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than image not found
     *
     * @return bool True on success, false if the image was not found
     */
    public function setSourceImageName($name, $hash, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'name',
        ]);

        try {
            $response = $this->call('PUT', $path, ['json' => $name]);
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }

        return '204' == $response->getStatusCode();
    }

    /**
     * Purge a source image from the CDN cache.
     *
     * Only available on paid accounts. Free accounts will receive a 403 response.
     *
     * The CDN purges one path per stack and options the image was rendered with, at most 15 at a time, and an
     * organization can purge 75 paths per hour. If the image has more paths than fit, one call purges only the first
     * ones and returns those. Use `deleteSourceImagesCache([$hash], $organization, $maxWait)` to purge all of them.
     *
     * @param string $hash         The Image hash
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than image not found
     *
     * @return array<int, string> Array of purged CDN paths; empty array if the image was not found
     */
    public function deleteSourceImageCache($hash, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'cache',
        ]);

        try {
            $response = $this->call('DELETE', $path);
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return [];
            }

            throw $e;
        }

        $decoded = json_decode($response->getBody()->getContents(), true);
        if (!\is_array($decoded) || !isset($decoded['items']) || !\is_array($decoded['items'])) {
            return [];
        }

        return $decoded['items'];
    }

    /**
     * Purge several source images (up to 100) from the CDN and render caches.
     *
     * Only available on paid accounts. One call purges the images in order, as many as the CDN takes at once and the
     * organization's hourly limit allows (both counted in CDN paths, one per stack and options an image was rendered
     * with). The rest comes back as 'pending', with 'retry_after', the seconds to wait before purging those.
     *
     * With $maxWait, the method waits that long at most and calls again with 'pending' until nothing is left. Without,
     * call it again with 'pending' yourself.
     *
     * @param array<int, string> $hashes       Image hashes
     * @param string             $organization Optional organization name
     * @param int                $maxWait      Seconds to wait for pending images in total, 0 to make one call only
     *
     * @throws GuzzleException If the request fails for another reason than the limits
     *
     * @return array{items: array<int, string>, done: array<int, string>, pending: array<int, string>, invalid: array<int, mixed>, retry_after: int|null} 'items' are the CDN paths purged, 'invalid' the entries that are not a hash
     */
    public function deleteSourceImagesCache(array $hashes, $organization = '', int $maxWait = 0): array
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            'cache',
            'delete',
        ]);

        $result = ['items' => [], 'done' => [], 'pending' => array_values($hashes), 'invalid' => [], 'retry_after' => null];
        $waited = 0;
        $first = true;
        while (true) {
            try {
                $response = $this->call('POST', $path, ['json' => $result['pending']]);
            } catch (BadResponseException $e) {
                // 429: nothing could be done now, 503: the CDN refused or a render cache couldn't be deleted. Both say
                // what is pending and when to retry.
                $response = $e->getResponse();
                if (429 !== $response->getStatusCode() && 503 !== $response->getStatusCode()) {
                    throw $e;
                }
            }

            $decoded = json_decode((string) $response->getBody(), true);
            if (!\is_array($decoded)) {
                $decoded = [];
            }
            $result['items'] = array_merge($result['items'], self::stringList($decoded['items'] ?? []));
            $result['done'] = array_merge($result['done'], self::stringList($decoded['done'] ?? []));
            if ($first && isset($decoded['invalid']) && \is_array($decoded['invalid'])) {
                $result['invalid'] = array_values($decoded['invalid']);
            }
            $first = false;
            $result['pending'] = self::stringList($decoded['pending'] ?? []);
            $result['retry_after'] = $response->hasHeader('Retry-After') ? max(0, (int) $response->getHeaderLine('Retry-After')) : null;

            if ([] === $result['pending'] || null === $result['retry_after'] || $waited + $result['retry_after'] > $maxWait) {
                return $result;
            }
            sleep($result['retry_after']);
            $waited += $result['retry_after'];
        }
    }

    /**
     * Get the source image alias for the given name.
     *
     * @param string $alias        The alias name
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImageAlias
     */
    public function getSourceImageAlias($alias, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            self::ALIAS_RESOURCE,
            $alias,
        ]);

        $contents = $this
            ->call('GET', $path)
            ->getBody()
            ->getContents();

        $data = json_decode($contents, true);
        if (!\is_array($data)) {
            throw new \RuntimeException('Invalid response when fetching alias: '.$contents);
        }

        return SourceImageAlias::createFromDecodedJsonResponse($data);
    }

    /**
     * Create or overwrite an alias that maps a name to a source image hash.
     *
     * The only option currently accepted is `['overwrite' => true]`, which allows replacing
     * an existing alias. Without it, the call fails if the alias already exists.
     *
     * @param string $alias        The alias name
     * @param string $hash         The source image hash the alias should point to
     * @param string $organization Optional organization name
     * @param array  $options      Optional options, currently ['overwrite' => bool]
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImageAlias
     */
    public function setSourceImageAlias($alias, $hash, $organization = '', $options = [])
    {
        $callOptions = ['json' => ['hash' => $hash]];
        if (isset($options['overwrite']) && $options['overwrite']) {
            $callOptions['query'] = ['overwrite' => 'true'];
        }

        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            self::ALIAS_RESOURCE,
            $alias,
        ]);

        $response = $this->call('PUT', $path, $callOptions);
        if (!($response->getStatusCode() >= 200 && $response->getStatusCode() < 300)) {
            throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
        }

        $data = json_decode($response->getBody()->getContents(), true);
        if (!\is_array($data)) {
            // server returns the alias object; fall back to constructing one from the inputs
            return new SourceImageAlias($this->getOrganizationName($organization), $alias, $hash);
        }

        return SourceImageAlias::createFromDecodedJsonResponse($data);
    }

    /**
     * Delete the alias mapping (does not invalidate the CDN cache; call
     * {@see Image::deleteSourceImageAliasCache()} for that).
     *
     * @param string $alias        The alias name
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than alias not found
     *
     * @return bool True on success, false if the alias was not found
     */
    public function deleteSourceImageAlias($alias, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            self::ALIAS_RESOURCE,
            $alias,
        ]);

        try {
            $response = $this->call('DELETE', $path);
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return false;
            }

            throw $e;
        }

        return '204' == $response->getStatusCode();
    }

    /**
     * Purge an alias from the CDN cache.
     *
     * Only available on paid accounts (rate-limited to 20 calls/hour).
     *
     * The CDN purges one path per stack and options the alias was rendered with, at most 15 at a time. If the alias
     * has more, one call purges only the first ones and returns those: call again after about 30 seconds for the
     * rest, until it returns an empty array. Each call counts against the hourly limit. While the CDN is still busy
     * with earlier purges of the organization, the API answers 429 and this method throws.
     *
     * @param string $alias        The alias name
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than alias not found
     *
     * @return array<int, string> Array of purged CDN paths; empty array if the alias was not found
     */
    public function deleteSourceImageAliasCache($alias, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            self::ALIAS_RESOURCE,
            $alias,
            'cache',
        ]);

        try {
            $response = $this->call('DELETE', $path);
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return [];
            }

            throw $e;
        }

        $decoded = json_decode($response->getBody()->getContents(), true);
        if (!\is_array($decoded) || !isset($decoded['items']) || !\is_array($decoded['items'])) {
            return [];
        }

        return $decoded['items'];
    }

    /**
     * @param string      $hash
     * @param string|null $organization
     */
    public function addAutolabels($hash, $organization = null): SourceImage
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'autolabel',
        ]);
        $response = $this->call('POST', $path);
        if (!($response->getStatusCode() >= 200 && $response->getStatusCode() < 300)) {
            throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
        }
        $content = $response->getBody()->getContents();

        return SourceImage::createFromJsonResponse($content);
    }

    /**
     * @param string[]            $languages
     * @param string              $hash
     * @param string|null         $organization
     * @param array{force?: bool} $options      if force is true, the description is generated again even if it already exists
     */
    public function addAutodescription($languages, $hash, $organization = null, array $options = []): SourceImage
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            'autodescription',
        ]);
        $force = isset($options['force']) && $options['force'] ? true : false;
        $response = $this->call('POST', $path, ['json' => ['languages' => $languages, 'force' => $force]]);
        if (!($response->getStatusCode() >= 200 && $response->getStatusCode() < 300)) {
            throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
        }
        $content = $response->getBody()->getContents();

        return SourceImage::createFromJsonResponse($content);
    }

    /**
     * Delete the given DynamicMetadata from a SourceImage.
     * Returns the new Hash for the SourceImage, it could be the same as the input one if the operation
     * did not change it.
     *
     * Supported options:
     *  - `['deletePrevious' => true]` — deletes the previous image from rokka (but not the binary, since that's still used). If not set, the original image is kept in rokka.
     *  - `['keepHash' => true]` — **FOOTGUN.** Removes the metadata in place without changing the image hash. Downstream caches (CloudFront, memcached, browser) will keep serving stale renders until manually invalidated. Mutually exclusive with `deletePrevious`.
     *
     * @param string $dynamicMetadataName The DynamicMetadata name
     * @param string $hash                The Image hash
     * @param string $organization        Optional organization name
     * @param array  $options             Optional options
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return string|false
     */
    public function deleteDynamicMetadata($dynamicMetadataName, $hash, $organization = '', $options = [])
    {
        if (empty($hash)) {
            throw new \LogicException('Missing image Hash.');
        }

        if (empty($dynamicMetadataName)) {
            throw new \LogicException('Missing DynamicMetadata name.');
        }

        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            self::DYNAMIC_META_RESOURCE,
            $dynamicMetadataName,
        ]);

        $callOptions = [];
        $deletePrevious = isset($options['deletePrevious']) && $options['deletePrevious'];
        $keepHash = isset($options['keepHash']) && $options['keepHash'];
        if ($keepHash && $deletePrevious) {
            throw new \LogicException('keepHash and deletePrevious are mutually exclusive');
        }
        if ($keepHash) {
            $callOptions['query'] = ['keepHash' => 'true'];
        } elseif ($deletePrevious) {
            $callOptions['query'] = ['deletePrevious' => 'true'];
        }

        $response = $this->call('DELETE', $path, $callOptions);

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            return $this->extractHashFromLocationHeader($response->getHeader('Location'));
        }

        // Throw an exception to be handled by the caller.
        throw new \LogicException($response->getBody()->getContents(), $response->getStatusCode());
    }

    /**
     * Add (or update) the given user-metadata field to the image.
     *
     * @param string $field        The field name
     * @param string $value        The field value
     * @param string $hash         The image hash
     * @param string $organization The organization name
     *
     * @throws GuzzleException
     *
     * @return bool
     */
    public function setUserMetadataField($field, $value, $hash, $organization = '')
    {
        return $this->doUserMetadataRequest([$field => $value], $hash, 'PATCH', $organization);
    }

    /**
     * Add the given fields to the user-metadata of the image.
     *
     * @param array  $fields       An associative array of "field-name => value"
     * @param string $hash         The image hash
     * @param string $organization The organization name
     *
     * @throws GuzzleException
     *
     * @return bool
     */
    public function addUserMetadata($fields, $hash, $organization = '')
    {
        return $this->doUserMetadataRequest($fields, $hash, 'PATCH', $organization);
    }

    /**
     * Set the given fields as the user-metadata of the image.
     *
     * @param array  $fields       An associative array of "field-name => value"
     * @param string $hash         The image hash
     * @param string $organization The organization name
     *
     * @throws GuzzleException
     *
     * @return bool
     */
    public function setUserMetadata($fields, $hash, $organization = '')
    {
        return $this->doUserMetadataRequest($fields, $hash, 'PUT', $organization);
    }

    /**
     * Delete the user-metadata from the given image.
     *
     * @param string $hash         The image hash
     * @param string $organization The organization name
     *
     * @throws GuzzleException
     *
     * @return bool
     */
    public function deleteUserMetadata($hash, $organization = '')
    {
        return $this->doUserMetadataRequest(null, $hash, 'DELETE', $organization);
    }

    /**
     * Delete the given field from the user-metadata of the image.
     *
     * @param string $field        The field name
     * @param string $hash         The image hash
     * @param string $organization The organization name
     *
     * @throws GuzzleException
     *
     * @return bool
     */
    public function deleteUserMetadataField($field, $hash, $organization = '')
    {
        return $this->doUserMetadataRequest([$field => null], $hash, 'PATCH', $organization);
    }

    /**
     * Delete the given fields from the user-metadata of the image.
     *
     * @param array  $fields       The fields name
     * @param string $hash         The image hash
     * @param string $organization The organization name
     *
     * @throws GuzzleException
     *
     * @return bool
     */
    public function deleteUserMetadataFields($fields, $hash, $organization = '')
    {
        $data = [];
        foreach ($fields as $value) {
            $data[$value] = null;
        }

        return $this->doUserMetadataRequest($data, $hash, 'PATCH', $organization);
    }

    /**
     * Get all user-metadata for an image.
     *
     * @param string $hash         The image hash
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return array<string, mixed>
     */
    public function getUserMetadata($hash, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            self::USER_META_RESOURCE,
        ]);

        $contents = $this
            ->call('GET', $path)
            ->getBody()
            ->getContents();

        $decoded = json_decode($contents, true);
        if (!\is_array($decoded)) {
            return [];
        }

        return $decoded;
    }

    /**
     * Get a single user-metadata field for an image.
     *
     * @param string $field        The field name
     * @param string $hash         The image hash
     * @param string $organization Optional organization name
     *
     * @throws GuzzleException If the request fails for a different reason than field not found
     *
     * @return mixed|null The field value, or null if the field (or image) does not exist
     */
    public function getUserMetadataField($field, $hash, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            self::USER_META_RESOURCE,
            $field,
        ]);

        try {
            $contents = $this
                ->call('GET', $path)
                ->getBody()
                ->getContents();
        } catch (GuzzleException $e) {
            if (404 == $e->getCode()) {
                return null;
            }

            throw $e;
        }

        return json_decode($contents, true);
    }

    /**
     * Returns url for accessing the image.
     *
     * @param string          $hash         Identifier Hash
     * @param string|StackUri $stack        Stack to apply (name or StackUri object)
     * @param string          $format       Image format for output [jpg|png|gif]
     * @param string          $name         Optional image name for SEO purposes
     * @param string          $organization Optional organization name (if different from default in client)
     *
     * @throws \RuntimeException
     *
     * @return UriInterface
     */
    public function getSourceImageUri($hash, $stack, $format = 'jpg', $name = null, $organization = null)
    {
        if ($this->renderBaseUrl) {
            $apiUri = new Uri($this->renderBaseUrl);
            $host = $apiUri->getHost();
        } else {
            $apiUri = new Uri($this->client->getConfig('base_uri'));
            // Removing the 'api.' part (third domain level)
            $parts = explode('.', $apiUri->getHost(), 2);
            $baseHost = array_pop($parts);
            $host = $this->getOrganizationName($organization).'.'.$baseHost;
        }

        $format = strtolower($format);
        $path = UriHelper::composeUri(['stack' => $stack, 'hash' => $hash, 'format' => $format, 'filename' => $name]);
        // Building the URI as "{scheme}://{organization}.{baseHost}[:{port}]/{stackName}/{hash}[/{name}].{format}"
        $parts = [
            'scheme' => $apiUri->getScheme(),
            'port' => $apiUri->getPort(),
            'host' => $host,
            'path' => $path->getPath(),
        ];

        return Uri::fromParts($parts);
    }

    /**
     * @param string|null $renderBaseUrl
     */
    public function setRenderBaseUrl($renderBaseUrl): void
    {
        $this->renderBaseUrl = $renderBaseUrl;
    }

    public function getRenderBaseUrl(): ?string
    {
        return $this->renderBaseUrl;
    }

    /**
     * Helper function to extract from a Location header the image hash, only the first Location is used.
     *
     * @param array $headers The collection of Location headers
     *
     * @return string|false
     */
    protected function extractHashFromLocationHeader(array $headers)
    {
        $location = reset($headers);

        // Check if we got a Location header, otherwise something went wrong here.
        if (empty($location)) {
            return false;
        }

        $uri = new Uri($location);
        $parts = explode('/', $uri->getPath());

        // Returning just the HASH part for "api.rokka.io/organization/sourceimages/{HASH}"
        $return = array_pop($parts);

        return $return;
    }

    /**
     * @return array<int, string>
     */
    private static function stringList(mixed $values): array
    {
        return \is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }

    /**
     * @param array|null $fields
     * @param string     $hash
     * @param string     $method
     * @param string     $organization
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return bool
     */
    private function doUserMetadataRequest($fields, $hash, $method, $organization = '')
    {
        $path = implode('/', [
            self::SOURCEIMAGE_RESOURCE,
            $this->getOrganizationName($organization),
            $hash,
            self::USER_META_RESOURCE,
        ]);
        $data = [];
        if ($fields) {
            $fields = $this->applyValueTransformationsToUserMeta($fields);
            $data = ['json' => $fields];
        }
        $response = $this->call($method, $path, $data);

        return true;
    }

    /**
     * Percent-encodes the characters that would break out of the quoted multipart filename parameter.
     *
     * Guzzle's MultipartStream puts the filename into the Content-Disposition header as is. Like browsers do
     * (WHATWG HTML, multipart/form-data encoding), `"`, CR and LF become %22, %0D and %0A. NUL and the
     * backslash (an escape character for PHP's multipart parser) are encoded too.
     */
    private static function escapeMultipartFilename(string $fileName): string
    {
        return strtr($fileName, [
            '"' => '%22',
            "\r" => '%0D',
            "\n" => '%0A',
            "\0" => '%00',
            '\\' => '%5C',
        ]);
    }

    private function applyValueTransformationsToUserMeta(array $fields): array
    {
        foreach ($fields as $key => $value) {
            if ($value instanceof \DateTime) {
                $fields[$key] = $value->setTimezone(new \DateTimeZone('UTC'))->format("Y-m-d\TH:i:s.v\Z");
            }
        }

        return $fields;
    }

    /**
     * @param string     $organization   Optional organization
     * @param array|null $options        Options for creating the image (like meta_user and meta_dynamic)
     * @param array      $requestOptions multipart options for the guzzle client
     *
     * @throws GuzzleException
     * @throws \RuntimeException
     *
     * @return SourceImageCollection
     */
    private function uploadSourceImageInternal($organization, $options, $requestOptions)
    {
        if (isset($options['meta_user'])) {
            $options['meta_user'] = $this->applyValueTransformationsToUserMeta($options['meta_user']);
            $requestOptions[] = [
                'name' => 'meta_user[0]',
                'contents' => json_encode($options['meta_user']),
            ];
        }

        if (isset($options['meta_static'])) {
            $options['meta_static'] = $this->applyValueTransformationsToUserMeta($options['meta_static']);
            $requestOptions[] = [
                'name' => 'meta_static[0]',
                'contents' => json_encode($options['meta_static']),
            ];
        }

        if (isset($options['options'])) {
            $requestOptions[] = [
                'name' => 'options[0]',
                'contents' => json_encode($options['options']),
            ];
        }

        if (isset($options['meta_dynamic'])) {
            foreach ($options['meta_dynamic'] as $key => $value) {
                if ($value instanceof DynamicMetadataInterface) {
                    $key = $value::getName();
                    $value = $value->getForJson();
                }
                $key = (string) $key;
                if (!preg_match('/\A[a-z0-9_]+\z/', $key)) {
                    throw new \InvalidArgumentException(\sprintf('Invalid dynamic metadata name "%s", only [a-z0-9_] is allowed.', addcslashes($key, "\0..\37\"\\")));
                }
                $requestOptions[] = [
                    'name' => 'meta_dynamic[0]['.$key.']',
                    'contents' => json_encode($value),
                ];
            }
        }

        if (isset($options['optimize_source']) && true === $options['optimize_source']) {
            $requestOptions[] = [
                'name' => 'optimize_source',
                'contents' => 'true',
            ];
        }

        $contents = $this
            ->call('POST', self::SOURCEIMAGE_RESOURCE.'/'.$this->getOrganizationName($organization), ['multipart' => $requestOptions])
            ->getBody()
            ->getContents();

        return SourceImageCollection::createFromJsonResponse($contents);
    }
}
