<?php
/*
 * PHP QR Code encoder
 *
 * Config file, feel free to modify
 */

    // Check if running in Docker container
    $isDocker = file_exists('/.dockerenv') || (getenv('container') !== false);
    define('QR_CACHEABLE', false);                                                         // no cache: it saves only 1-2 ms per code and would need a writable directory
    define('QR_CACHE_DIR', false);                                                         // unused without cache, but the library still references it

    if ($isDocker) {
        define('QR_LOG_DIR', "/var/log/phpqrcode/");
    } else {
        define('QR_LOG_DIR', dirname(__FILE__).DIRECTORY_SEPARATOR);                                // default error logs dir
    }

    define('QR_FIND_BEST_MASK', true);                                                          // if true, estimates best mask (spec. default, but extremally slow; set to false to significant performance boost but (propably) worst quality code
    define('QR_FIND_FROM_RANDOM', false);                                                       // if false, checks all masks available, otherwise value tells count of masks need to be checked, mask id are got randomly
    define('QR_DEFAULT_MASK', 2);                                                               // when QR_FIND_BEST_MASK === false

    define('QR_PNG_MAXIMUM_SIZE',  1024);                                                       // maximum allowed png image width (in pixels), tune to make sure GD and PHP can handle such big images
