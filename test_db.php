<?php
try {
    new PDO('mysql:host=139.99.52.78;port=3306;dbname=paddocki_kerjasela', 'paddocki_kerjasela', 'Rq3tf6tfsU8EPmpruh8D');
    echo "OK";
} catch (Exception $e) {
    echo "ERR";
}
