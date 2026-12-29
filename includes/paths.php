<?php
/** Where things are on disk. */

/** The folder browsers are served from: public/ once assets/ has moved there, until then the app folder. */
function engage_public_dir(?string $appRoot = null): string {
    $appRoot = $appRoot ?? dirname(__DIR__);
    return is_dir($appRoot . '/public/assets') ? $appRoot . '/public' : $appRoot;
}
