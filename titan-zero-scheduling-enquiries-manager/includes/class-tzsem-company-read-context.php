<?php
/** Company boundary for administrative dashboard and calendar database reads. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class TZSEM_Company_Read_Context {
    public static function id() {
        if ( ! class_exists( 'TZSEM_Scoped_Store' ) || ! is_callable( array( 'TZSEM_Scoped_Store', 'company_id' ) ) ) { return 0; }
        $id = TZSEM_Scoped_Store::company_id();
        return is_numeric( $id ) && (int) $id > 0 ? (int) $id : 0;
    }
}
