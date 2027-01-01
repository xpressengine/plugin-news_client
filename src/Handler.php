<?php
/**
 * Handler.php
 *
 * This file is part of the Xpressengine package.
 *
 * PHP version 7
 *
 * @category    NewsClient
 * @package     Xpressengine\Plugins\NewsClient
 * @author      XE Developers <developers@xpressengine.com>
 * @copyright   2019 Copyright XEHub Corp. <https://www.xehub.io>
 * @license     http://www.gnu.org/licenses/lgpl-3.0-standalone.html LGPL
 * @link        https://xpressengine.io
 */

namespace Xpressengine\Plugins\NewsClient;

use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use PDO;
use Xpressengine\Config\ConfigManager;
use Xpressengine\Plugin\PluginEntity;
use Xpressengine\Plugin\PluginHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use UnexpectedValueException;

/**
 * Handler
 *
 * @category    NewsClient
 * @package     Xpressengine\Plugins\NewsClient
 * @author      XE Developers <developers@xpressengine.com>
 * @copyright   2019 Copyright XEHub Corp. <https://www.xehub.io>
 * @license     http://www.gnu.org/licenses/lgpl-3.0-standalone.html LGPL
 * @link        https://xpressengine.io
 */
class Handler
{
    protected $cache;

    protected $configs;

    protected $plugins;

    protected $db;

    protected $request;

    protected $domain = 'https://news.xpressengine.io';

    protected $cacheKey = 'news_client::report';
    protected $configKey = 'news_client';

    protected $interval = 60;   // minute

    /**
     * Handler constructor.
     *
     * @param CacheContract   $cache   cache contract
     * @param ConfigManager   $configs config manager
     * @param PluginHandler   $plugins plugin handler
     * @param DatabaseManager $db      db manager
     * @param Request         $request request
     */
    public function __construct(
        CacheContract $cache,
        ConfigManager $configs,
        PluginHandler $plugins,
        DatabaseManager $db,
        Request $request
    ) {
        $this->cache = $cache;
        $this->configs = $configs;
        $this->plugins = $plugins;
        $this->db = $db;
        $this->request = $request;
    }

    /**
     * get data
     *
     * @return object
     */
    public function getData()
    {
        if (!$this->cache->has($this->cacheKey)) {
            $this->cache->put($this->cacheKey, true, $this->interval);

            try {
                $this->sendCoreVersion();

                if ($this->isAgree()) {
                    $this->sendInformation();
                }
            } catch (GuzzleException | UnexpectedValueException $e) {
                report($e);
            }
        }

        try {
            return $this->getNewsData();
        } catch (GuzzleException | UnexpectedValueException $e) {
            report($e);

            return (object) ['version' => null, 'news' => []];
        }
    }

    /**
     * send core version
     *
     * @return void
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    protected function sendCoreVersion()
    {
        $client = $this->makeClient();

        $response = $client->request('post', $this->url('news'), [
            'headers' => [
                'REQUESTURL' => $this->request->root()
            ],
            'form_params' => [
                'package' => 'XE',
                'version' => __XE_VERSION__,
//                'location' => 'ko'
            ]
        ]);

        if ($response->getStatusCode() != 200) {
            throw new UnexpectedValueException('Unexpected report status: '.$response->getStatusCode());
        }
    }

    /**
     * get news data
     *
     * @return mixed
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    protected function getNewsData()
    {
        $client = $this->makeClient();
        $response = $client->request('get', $this->url('news'));

        $data = json_decode((string) $response->getBody());
        if (!isset($data->version, $data->news) || !is_array($data->news)) {
            throw new UnexpectedValueException('Invalid news response.');
        }

        foreach ($data->news as $item) {
            if (!isset($item->type, $item->title, $item->content, $item->createdAt)
                || !is_string($item->type) || !is_string($item->title) || !is_string($item->content)
                || !is_string($item->createdAt) || ($item->type !== 'link' && !isset($item->id))) {
                throw new UnexpectedValueException('Invalid news item.');
            }
        }

        return $data;
    }

    /**
     * url
     *
     * @param string $page page
     *
     * @return string
     */
    protected function url($page)
    {
        return rtrim($this->domain, '/') . '/' . $page;
    }

    /**
     * make client
     *
     * @return Client
     */
    protected function makeClient()
    {
        return new Client([
            'connect_timeout' => 2,
            'timeout' => 5,
        ]);
    }

    /**
     * get config
     *
     * @return \Xpressengine\Config\ConfigEntity
     */
    public function getConfig()
    {
        return $this->configs->get($this->configKey);
    }

    /**
     * check is agree
     *
     * @return mixed
     */
    public function isAgree()
    {
        return $this->configs->getVal($this->configKey . '.collectAgree');
    }

    /**
     * set agree
     *
     * @param bool $bool set agree value
     *
     * @return void
     */
    public function setAgree($bool = true)
    {
        $this->configs->setVal($this->configKey . '.collectAgree', $bool);
    }

    /**
     * send information
     *
     * @return void
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    protected function sendInformation()
    {
        $os = $this->getOS();
        $php = $this->getPHP();
        $db = $this->getDB();

        $client = $this->makeClient();

        $response = $client->request('post', $this->url('envs'), [
            'headers' => [
                'REQUESTURL' => $this->request->root()
            ],
            'form_params' => [
                'os_name' => $os['name'],
                'os_release' => $os['release'],
                'os_version' => $os['version'],
                'http' => $this->getHttp(),
                'php_version' => $php['version'],
                'php_version_id' => $php['versionId'],
                'php_extensions' => $php['extensions'],
                'db_driver' => $db['driver'],
                'db_version' => $db['version'],
                'plugins' => $this->getPlugin()
            ]
        ]);

        if ($response->getStatusCode() != 200) {
            throw new UnexpectedValueException('Unexpected report status: '.$response->getStatusCode());
        }
    }

    /**
     * get os
     *
     * @return array
     */
    protected function getOS()
    {
        return [
            'name' => php_uname('s'),
            'release' => php_uname('r'),
            'version' => php_uname('v')
        ];
    }

    /**
     * get http
     *
     * @return array|string
     */
    protected function getHttp()
    {
        return $this->request->server('SERVER_SOFTWARE');
    }

    /**
     * get php info
     *
     * @return array
     */
    protected function getPHP()
    {
        return [
            'version' => phpversion(),
            'versionId' => defined('PHP_VERSION_ID') ? constant('PHP_VERSION_ID') : call_user_func(function () {
                $version = explode('.', phpversion());

                return $version[0] * 10000 + $version[1] * 100 + $version[2];
            }),
            'extensions' => implode(',', array_map(function ($ext) {
                return strtolower($ext);
            }, get_loaded_extensions()))
        ];
    }

    /**
     * get db info
     *
     * @return array
     */
    protected function getDB()
    {
        /** @var PDO $pdo */
        $pdo = $this->db->getPdo();

        return [
            'driver' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
            'version' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)
        ];
    }

    /**
     * get plugin
     *
     * @return array
     */
    protected function getPlugin()
    {
        $plugins = [];
        $collection = $this->plugins->getAllPlugins(true);
        /** @var PluginEntity $plugin */
        foreach ($collection as $plugin) {
            $plugins[$plugin->getId()] = [
                'version' => $plugin->getInstalledVersion(),
                'activated' => $plugin->isActivated()
            ];
        }

        return $plugins;
    }
}
