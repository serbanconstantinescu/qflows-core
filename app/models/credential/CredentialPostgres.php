<?php


//a PostgreSQL server (pdo_pgsql), for the Database step. TLS: libpq's sslmode. Statement time limit: statement_timeout

namespace models\credential;

class CredentialPostgres extends CredentialDatabase {
    public static $label = 'PostgreSQL';
    //database:pgsql: the credentials of the Postgres step (models\node\NodeAppPostgres)
    public static $provides = [ 'database', 'database:pgsql' ];

    const TYPE = 'pgsql';
    const PORT = 5432;
    const SSLMODES = [ 'disable' => 'None', 'prefer' => 'Encrypted when the server offers it', 'require' => 'Encrypted (certificate not checked)', 'verify-full' => 'Encrypted, certificate and name checked' ];

    public function getSchema() {
	return array_merge(parent::getSchema(), $this->serverSchema([ 'Database', true, false, 'sales' ]), [
	    [
		'key' => 'sslmode',
		'type' => 'select',
		'label' => 'TLS',
		'required' => true,
		'default' => 'prefer',
		'choices' => self::SSLMODES,
	    ],
	]);
    }

    protected function dsn($driver, $timeout, $address) {
	$mode = isset(self::SSLMODES[$this->sslmode]) ? $this->sslmode : 'prefer';
	//host: the name the certificate is checked for
	return [ 'pgsql:host=' . self::quoted(trim($this->dsnValue('host'), '[]')) . ";hostaddr={$address};port=" . $this->port() . ';dbname=' . self::quoted($this->dsnValue('database'))
	    . ";sslmode={$mode};connect_timeout={$timeout}", [] ];
    }

    //a value of libpq's settings: in quotes, for a space in it would start another setting (a database `x hostaddr=127.0.0.1`)
    private static function quoted($value) {
	return "'" . addcslashes($value, "\\'") . "'";
    }

    protected function afterConnect(\PDO $pdo, $driver, $timeout) {
	$pdo->exec('SET statement_timeout = ' . ((int)$timeout * 1000));
    }
}
