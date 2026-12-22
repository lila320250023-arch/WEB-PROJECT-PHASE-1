<?php
// For "php -S": hide private folders. Apache uses the .htaccess files instead.
if (preg_match("#^/+(data|db)(/|$)#i", rawurldecode($_SERVER["REQUEST_URI"]))) { http_response_code(404); return true; }
return false;
