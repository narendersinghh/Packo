<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Extra panels on the lead and job pages. Each class in app/Slots/Lead or app/Slots/Job gives the data for the
 * screen part with the same name in resources/js/slots/lead or resources/js/slots/job. Returning null hides the panel.
 */
class Slots
{
    public static function data(string $page, Model $record): array
    {
        $data = [];
        foreach (glob(app_path("Slots/{$page}/*.php")) as $file) {
            $name = basename($file, '.php');
            $data[$name] = ("App\\Slots\\{$page}\\{$name}")::data($record);
        }

        return $data;
    }
}
