<?php
declare(strict_types=1);
namespace JH\Misc;

/**
 * 	WILL CHECK THE POST DATA FOR DUPLICATE AND FILTERS IT AND RETURN FOR SQL QUERY row NAME and data for prepared statements
 */
class MakeQuery
{


    public string $row;
    public array $data;

        /**
         * Summary of __construct
         * @param array $a expecting array in [[post_var,check_var,row_name],[post_var,check_var,row_name]]
         */
        public function __construct(array $a)
        {
            $this->row = '';
            $this->data = [];
            if(\is_array($a)){
                $c_arr = \count($a);
                for ($i=0; $i < $c_arr; $i++) {
                    if($a[$i][1]!=$a[$i][0]){
                        $this->row .= $a[$i][2].'=?,';
                        array_push($this->data,$a[$i][0]);
                    }
                }
            }
        }

        /**
         * getRow will provide row name with identifiers
         * @return string
         */
        public function getRow():?string
        {
            //return rows
            return rtrim($this->row, ",");
        }
        /**
         * getData will provide data for the identifiers in array to execute query
         * @return array
         */
        public function getData():?array
        {
            //return data for the rows
            return $this->data;
        }
}
