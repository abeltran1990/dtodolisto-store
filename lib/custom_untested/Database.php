<?php

class Database {

    private $connection;
    private $servername;
    private $username;
    private $password;
    private $dbname;

    public function __construct($credentials){
        if(!isset($credentials)) {
            throw new \InvalidArgumentException('Invalid Credentials');
        }
        $this->servername = $credentials->servername;
        $this->username = $credentials->username;
        $this->password = $credentials->password;
        $this->dbname = $credentials->dbname;
    }

    public function connect(){
        // Create connection
        $conn = new mysqli($this->servername, $this->username, $this->password, $this->dbname);
        // Check connection
        if ($conn->connect_error) {
            throw new \Exception("Connection failed: " . $conn->connect_error);
        }

        $this->connection = $conn;
    }
    public function disconnect(){
        $this->connection->close();
        $this->connection = null;
    }

    public function select($query){
        
        
        try {
            $this->connect();
            $result = $this->connection->query($query);
            if ($result && $result->num_rows > 0) {
                $records = [];
                while($row = $result->fetch_assoc()) {
                    $records[] = (object) $row;
                }
                

                return $records;
            }
            return [];
        }
        catch(Exception $e){
            throw $e;
        }
        finally{
            if(isset($this->connection)){
                $this->disconnect();
            }
        }
    }

    public function prepared($query, $type = null, $params = null){
        $success = true;
        try {
            $this->connect();
            $stmt = $this->connection->prepare($query);
            if($type != null && $params != null){
                $stmt->bind_param($type, ...$params);
            }

            if ($stmt === false) {
                trigger_error($this->mysqli->error, E_USER_ERROR);
                return;
            }

            // var_dump($stmt->execute);
            // var_dump($stmt);
            // var_dump($query);
            // var_dump(...$params);
            // var_dump($type);
            $stmt->execute();
            $stmt->close();
            //return true;
        }
        catch(Exception $e){
            $success = false;
            $this->disconnect();
            throw $e;
        }
        finally{
            if(isset($this->connection)){
                $this->disconnect();
            }
            return $success;
        }
    }

    

}


?>