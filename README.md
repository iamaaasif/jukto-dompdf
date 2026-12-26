# jukto/dompdf

Bangla and other complex scripts in PDFs made with dompdf, drawn and copied
correctly. Works with laravel-dompdf.

```sh
composer require jukto/dompdf
```

```php
<?php

use Dompdf\Dompdf;
use Jukto\Dompdf\Jukto;
use Jukto\Dompdf\JuktoCanvas;

require 'vendor/autoload.php';

Jukto::configure(['fonts' => ['Bangla' => __DIR__ . '/NotoSansBengali-Regular.ttf']]);

$dompdf = new Dompdf(['pdfBackend' => JuktoCanvas::class]);
$dompdf->loadHtml('<p style="font-family: Bangla">ক্ষুদ্র উদ্যোক্তার চালান</p>', 'UTF-8');
$dompdf->render();
file_put_contents('invoice.pdf', $dompdf->output());
```

Needs PHP 8.1 or later (64 bit) and either the FFI extension with
`libharfbuzz0b` and `libharfbuzz-subset0`, or a running
[`@jukto/server`](https://iamaaasif.github.io/jukto/guide/server).

[Guide](https://iamaaasif.github.io/jukto/guide/dompdf) · MIT

This repository is a read-only copy of a directory of
[iamaaasif/jukto](https://github.com/iamaaasif/jukto). Please open issues and pull
requests there.
