<?php
declare(strict_types=1);
namespace JH\Page;
//class to generate html contents for forms
//class to check submitted form data and perform validations.
class FormControl
{
    public static function checkBox(array $p,array $d):string
    {
    //$t - type of content to generate, $p - properties for html, $d - data in array
    //expecting $p array like [id,name,selected_option]
    //array input should be in like example for 3 option check box:
    //[[option 1, value 1],[option 2, value 2],[option 3, value 3]]
      $n = \count($d);
      $out = "";
      if(\is_array($d) && ($n >= 1) && \is_array($p)){
        $idPrefix = htmlspecialchars((string) $p[0], ENT_QUOTES, 'UTF-8');
        $nameAttr = htmlspecialchars((string) $p[1], ENT_QUOTES, 'UTF-8');
        for ($i=0; $i < $n; $i++) {
          $valAttr = htmlspecialchars((string) $d[$i][1], ENT_QUOTES, 'UTF-8');
          $labelText = htmlspecialchars((string) $d[$i][0], ENT_QUOTES, 'UTF-8');
          $checked = ($p[2] == $d[$i][1]) ? 'checked' : '';
          $out .= '<div class="form-check form-check-inline">
          <input class="form-check-input" type="radio" name="'.$nameAttr.'" id="'.$idPrefix.$i.'" value="'.$valAttr.'" '.$checked.'>
          <label class="form-check-label" for="'.$idPrefix.$i.'">'.$labelText.'</label>
          </div>';
        }
      }
      return $out;
    }

    public static function checkPostData(mixed $old,mixed $new):bool
    {
      return ($old==$new)?true:false;
    }
}
