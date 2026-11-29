<?php
/**
 * Vercel Serverless Function wrapper for root index.php.
 */
chdir(dirname(__DIR__));
require __DIR__ . '/../index.php';
