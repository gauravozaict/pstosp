<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
echo class_exists('Firebase\JWT\ExpiredException') ? 'yes' : 'no';
