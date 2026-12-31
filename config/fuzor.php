<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Index directory
    |--------------------------------------------------------------------------
    |
    | Every searchable model has its own index: one SQLite file in this
    | directory, named after the model's searchableAs(). The directory is
    | created on the first write. Keep it on a local disk, not on NFS.
    |
    */

    'path' => env('FUZOR_PATH', storage_path('fuzor')),

];
