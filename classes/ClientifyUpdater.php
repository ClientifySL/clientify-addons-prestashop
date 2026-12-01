<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class ClientifyUpdater
{
    const GITHUB_REPO = 'ClientifySL/clientify-addons-prestashop';
    const GITHUB_API  = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
    const CACHE_KEY   = 'CLIENTIFY_UPDATE_CACHE';
    const CACHE_TTL   = 3600; // 1 hora

    /**
     * Retorna info de la última release o null si hay error.
     * Resultado cacheado en PS Configuration para no abusar de la API.
     */
    public static function getLatestRelease()
    {
        $cached = Configuration::get(self::CACHE_KEY);
        if ($cached) {
            $data = json_decode($cached, true);
            if ($data && isset($data['fetched_at']) && (time() - $data['fetched_at']) < self::CACHE_TTL) {
                // Tambien se cachea el fallo: si GitHub no es accesible desde el servidor,
                // no se vuelve a esperar el timeout en cada pagina del back office.
                return empty($data['failed']) ? $data : null;
            }
        }

        $ch = curl_init(self::GITHUB_API);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT      => 'PrestaShop-Clientify-Updater',
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $release = ($httpCode === 200 && $response) ? json_decode($response, true) : null;
        if (!isset($release['tag_name'])) {
            Configuration::updateValue(self::CACHE_KEY, json_encode(array('failed' => true, 'fetched_at' => time())));
            return null;
        }

        $zipUrl = null;
        foreach ($release['assets'] as $asset) {
            if (strpos($asset['name'], '.zip') !== false) {
                $zipUrl = $asset['browser_download_url'];
                break;
            }
        }

        $data = [
            'version'    => ltrim($release['tag_name'], 'v'),
            'tag'        => $release['tag_name'],
            'zip_url'    => $zipUrl,
            'body'       => isset($release['body']) ? $release['body'] : '',
            'html_url'   => $release['html_url'],
            'fetched_at' => time(),
        ];

        Configuration::updateValue(self::CACHE_KEY, json_encode($data));
        return $data;
    }

    /**
     * Compara versión remota con la instalada.
     */
    public static function hasUpdate($currentVersion)
    {
        $release = self::getLatestRelease();
        if (!$release) {
            return false;
        }
        return version_compare($release['version'], $currentVersion, '>');
    }

    /**
     * Descarga el ZIP de la release, extrae y reemplaza los archivos del módulo.
     * Retorna ['success' => bool, 'message' => string]
     */
    public static function doUpdate($currentVersion)
    {
        $release = self::getLatestRelease();

        if (!$release) {
            AdminClientifyController::addLog('error', 'Auto-update: no se pudo obtener informacion de la ultima version desde GitHub.');
            return ['success' => false, 'message' => 'No se pudo obtener información de la última versión.'];
        }

        if (!version_compare($release['version'], $currentVersion, '>')) {
            return ['success' => false, 'message' => 'Ya tienes la versión más reciente instalada.'];
        }

        if (!$release['zip_url']) {
            AdminClientifyController::addLog('error', 'Auto-update: la release ' . $release['version'] . ' no tiene ningun asset .zip.');
            return ['success' => false, 'message' => 'No se encontró el archivo ZIP en la release.'];
        }

        // Directorio temporal
        $tmpDir  = sys_get_temp_dir() . '/clientify_update_' . time();
        $zipFile = $tmpDir . '/release.zip';
        mkdir($tmpDir, 0755, true);

        // Descargar ZIP
        $ch = curl_init($release['zip_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $zipData = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$zipData) {
            AdminClientifyController::addLog('error', 'Auto-update: fallo al descargar el ZIP (HTTP ' . $httpCode . ') desde ' . $release['zip_url']);
            self::cleanTmp($tmpDir);
            return ['success' => false, 'message' => 'Error al descargar el archivo de actualización (HTTP ' . $httpCode . ').'];
        }

        file_put_contents($zipFile, $zipData);

        // Extraer ZIP
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            AdminClientifyController::addLog('error', 'Auto-update: no se pudo abrir el ZIP descargado (' . $zipFile . ').');
            self::cleanTmp($tmpDir);
            return ['success' => false, 'message' => 'No se pudo abrir el archivo ZIP descargado.'];
        }

        $extractDir = $tmpDir . '/extracted';
        mkdir($extractDir, 0755, true);
        $extracted = $zip->extractTo($extractDir);
        $zip->close();

        if (!$extracted) {
            AdminClientifyController::addLog('error', 'Auto-update: no se pudo extraer el ZIP en ' . $extractDir);
            self::cleanTmp($tmpDir);
            return ['success' => false, 'message' => 'No se pudo extraer el archivo ZIP descargado.'];
        }

        // El ZIP tiene carpeta clientify/ dentro — buscarla
        $moduleSource = $extractDir . '/clientify';
        if (!is_dir($moduleSource)) {
            // Buscar cualquier subcarpeta
            $dirs = glob($extractDir . '/*', GLOB_ONLYDIR);
            if (!empty($dirs)) {
                $moduleSource = $dirs[0];
            }
        }

        if (!is_dir($moduleSource)) {
            AdminClientifyController::addLog('error', 'Auto-update: estructura del ZIP invalida, no se encontro la carpeta del modulo en ' . $extractDir);
            self::cleanTmp($tmpDir);
            return ['success' => false, 'message' => 'Estructura del ZIP inválida: no se encontró la carpeta del módulo.'];
        }

        $moduleDir = rtrim(_PS_MODULE_DIR_, '/') . '/clientify';

        // Antes de tocar nada, comprobar que se puede escribir en todos los destinos:
        // si no, se abortaria a medias y quedaria una mezcla de archivos de dos versiones
        $notWritable = array();
        self::findNotWritable($moduleSource, $moduleDir, '', $notWritable);
        if (!empty($notWritable)) {
            return self::failCopy($tmpDir, 'sin permisos de escritura', $notWritable);
        }

        // clientify.php y config.xml (que llevan la version) se copian al final: si algo
        // falla antes, el modulo sigue en la version anterior y se puede reintentar
        $versionFiles = array('clientify.php', 'config.xml');
        $failed = array();
        self::copyDirectory($moduleSource, $moduleDir, '', $failed, $versionFiles);
        if (empty($failed)) {
            foreach ($versionFiles as $file) {
                if (is_file($moduleSource . '/' . $file) && !@copy($moduleSource . '/' . $file, $moduleDir . '/' . $file)) {
                    $failed[] = $file;
                }
            }
        }

        // Invalidar OPcache para que PHP lea los archivos nuevos (tambien si la copia fallo a medias)
        if (function_exists('opcache_reset')) {
            opcache_reset();
        } elseif (function_exists('opcache_invalidate')) {
            opcache_invalidate($moduleDir . '/clientify.php', true);
        }

        if (!empty($failed)) {
            return self::failCopy($tmpDir, 'fallo al copiar', $failed);
        }

        // Actualizar versión en ps_module para que el gestor de módulos la refleje
        $versionUpdated = Db::getInstance()->execute(
            "UPDATE `" . _DB_PREFIX_ . "module` SET `version` = '" . pSQL($release['version']) . "' WHERE `name` = 'clientify'"
        );
        AdminClientifyController::addLog(
            $versionUpdated ? 'success' : 'error',
            'DB version update to ' . $release['version'] . ': ' . ($versionUpdated ? 'OK' : Db::getInstance()->getMsgError())
        );

        // Limpiar tmp, caché del updater, Smarty y caché de Symfony/PS
        self::cleanTmp($tmpDir);
        Configuration::deleteByName(self::CACHE_KEY);
        Tools::clearSmartyCache();
        self::clearPsCache();

        AdminClientifyController::addLog('success', 'Auto-update: modulo actualizado a la version ' . $release['version'] . ' correctamente.');

        return ['success' => true, 'message' => 'Módulo actualizado a la versión ' . $release['version'] . ' correctamente.'];
    }

    /**
     * Copia $src en $dst y anota en $failed las rutas (relativas al modulo) que no se
     * pudieron crear o copiar. $skip son archivos de la raiz que no se copian aqui.
     */
    private static function copyDirectory($src, $dst, $rel, array &$failed, array $skip = array())
    {
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) {
            $failed[] = ($rel === '' ? '.' : $rel) . '/';
            return;
        }
        $dir = opendir($src);
        while (($file = readdir($dir)) !== false) {
            if ($file === '.' || $file === '..' || ($rel === '' && in_array($file, $skip))) {
                continue;
            }
            $srcPath = $src . '/' . $file;
            $dstPath = $dst . '/' . $file;
            $relPath = $rel === '' ? $file : $rel . '/' . $file;
            if (is_dir($srcPath)) {
                self::copyDirectory($srcPath, $dstPath, $relPath, $failed);
            } elseif (!@copy($srcPath, $dstPath)) {
                $failed[] = $relPath;
            }
        }
        closedir($dir);
    }

    /**
     * Recorre $src y anota en $notWritable los destinos de $dst donde no se podria escribir:
     * archivos existentes sin permiso de escritura, o carpetas donde no se pueden crear los nuevos.
     */
    private static function findNotWritable($src, $dst, $rel, array &$notWritable)
    {
        if (!is_dir($dst)) {
            // La carpeta se creara: basta con poder escribir en la carpeta padre existente
            $parent = dirname($dst);
            while (!is_dir($parent) && dirname($parent) !== $parent) {
                $parent = dirname($parent);
            }
            if (!is_writable($parent)) {
                $notWritable[] = $rel . '/';
            }
            return;
        }
        $dirWritable = is_writable($dst);
        $dir = opendir($src);
        while (($file = readdir($dir)) !== false) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $srcPath = $src . '/' . $file;
            $dstPath = $dst . '/' . $file;
            $relPath = $rel === '' ? $file : $rel . '/' . $file;
            if (is_dir($srcPath)) {
                self::findNotWritable($srcPath, $dstPath, $relPath, $notWritable);
            } elseif (file_exists($dstPath) ? !is_writable($dstPath) : !$dirWritable) {
                $notWritable[] = $relPath;
            }
        }
        closedir($dir);
    }

    private static function failCopy($tmpDir, $reason, array $paths)
    {
        $shown = array_slice($paths, 0, 20);
        $more = count($paths) > 20 ? ' (y ' . (count($paths) - 20) . ' mas)' : '';
        AdminClientifyController::addLog(
            'error',
            'Auto-update: ' . $reason . ' en modules/clientify/: ' . implode(', ', $shown) . $more
        );
        self::cleanTmp($tmpDir);
        return [
            'success' => false,
            'message' => 'No se pudo actualizar el módulo: ' . $reason . ' en ' . count($paths)
                . ' archivo(s) de modules/clientify/ (' . implode(', ', array_slice($paths, 0, 5)) . (count($paths) > 5 ? ', ...' : '')
                . '). Revisa los permisos de la carpeta del módulo o sube el ZIP manualmente.',
        ];
    }

    private static function clearPsCache()
    {
        // Caché de Symfony (PS 8+)
        $cacheDirs = [
            _PS_ROOT_DIR_ . '/var/cache/prod/',
            _PS_ROOT_DIR_ . '/var/cache/dev/',
        ];
        foreach ($cacheDirs as $dir) {
            if (is_dir($dir)) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($files as $file) {
                    try {
                        $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
                    } catch (Exception $e) {
                        // ignorar errores de permisos en archivos individuales
                    }
                }
            }
        }
    }

    private static function cleanTmp($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
        }
        rmdir($dir);
    }
}
