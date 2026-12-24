<?php
/**
 * Where things are on disk. Use these instead of DOCUMENT_ROOT or a relative path into assets/, so the web
 * root can move to public/ without code changes (docs/PUBLIC_WEB_ROOT.md).
 */

/** The folder browsers are served from: public/ once assets/ has moved there, until then the app folder. */
function engage_public_dir(?string $appRoot = null): string {
    $appRoot = $appRoot ?? dirname(__DIR__);
    return is_dir($appRoot . '/public/assets') ? $appRoot . '/public' : $appRoot;
}
