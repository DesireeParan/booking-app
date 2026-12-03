<?php

namespace App\Actions;

class CiStyleProbe
{
    public function check( $value ) {
            if($value){
        return   'yes';
            }
            return 'no';
    }
}
