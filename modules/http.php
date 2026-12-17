<?php
// Version 1.1.0 - AuthAPICall() sends DPoP proofs; 1.0.0 moved from functions.php
//
// Outbound HTTP: APICall() (curl) and AuthAPICall() (key/secret -> token ->
// call). Moved out of functions.php 2026-10-24; functions.php still loads this
// file. On failure APICall() alerts through sendSlackAlert(), which stays in
// functions.php, and reads _CFG_NAME / _CFG_BASE.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/dpop.php';

function APICall($url, $method, $content_type, $options = null) {

    try {

        // Sets up different options for calling
        $headers = array();
        // $bodymode = 'array'; // This was the old way, json is the new default. This needs to be tested
        $bodymode = 'json';
        /*
            'json': default is to send a json string
            'raw': expects an array or a json string
            'formdata': expects an array
            'urlencoded': expects an array
            'file': ?
            'graphql': ?
        */

        $postfields = null;
        $get_request_headers = false;
        $get_response_headers = false;
        $response_headers = array();

        if (($options) && (is_array($options))) {
            if (isset($options['headers'])) {
                $headers = $options['headers'];
            }
            if (isset($options['bodymode'])) {
                $bodymode = $options['bodymode'];
            }
             // This was the old way, json is the new default. This needs to be tested
            // if (isset($options['postfields'])) {
                // if ($bodymode == 'array') {
                    // $postfields = json_encode($options['postfields']);
                // } else {
                    // $postfields = $options['postfields'];
                // }
            // }
            if ( ($bodymode == 'json') || ($bodymode == 'raw') ) {
                if (isset($options['raw'])) {
                    if (is_array($options['raw'])) {
                        $postfields = json_encode($options['raw']);
                    } else {
                        $postfields = $options['raw'];
                    }
                } elseif (isset($options['postfields'])) {
                    if (is_array($options['postfields'])) {
                        $postfields = json_encode($options['postfields']);
                    } else {
                        $postfields = $options['postfields'];
                    }
                }
            } elseif ($bodymode == 'formdata') {
                if (isset($options['formdata'])) {
                    if (is_array($options['formdata'])) {
                        $postfields = $options['formdata'];
                    } elseif (json_validate($options['formdata'])) {
                        $postfields = json_decode($options['formdata']);
                    } else {
                        $postfields = $options['formdata'];
                    }
                } elseif (isset($options['postfields'])) {
                    if (is_array($options['postfields'])) {
                        $postfields = json_encode($options['postfields']);
                    } elseif (json_validate($options['postfields'])) {
                        $postfields = json_decode($options['postfields']);
                    } else {
                        $postfields = $options['postfields'];
                    }
                }
            } elseif ($bodymode == 'urlencoded') {
                if (isset($options['urlencoded'])) {
                    if (is_array($options['urlencoded'])) {
                        $postfields = $options['urlencoded'];
                    } elseif (json_validate($options['urlencoded'])) {
                        $postfields = json_decode($options['urlencoded']);
                    } else {
                        $postfields = $options['urlencoded'];
                    }
                } elseif (isset($options['postfields'])) {
                    if (is_array($options['postfields'])) {
                        $postfields = json_encode($options['postfields']);
                    } elseif (json_validate($options['postfields'])) {
                        $postfields = json_decode($options['postfields']);
                    } else {
                        $postfields = $options['postfields'];
                    }
                }
            }

            if (isset($options['request_headers'])) {
                $get_request_headers = true;
            }
            if (isset($options['response_headers'])) {
                $get_response_headers = true;
            }
        }
        if ($content_type) {
            $headers[] = 'Content-Type: '.$content_type;
        }

        $curl = curl_init();
        $curl_options = array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true, // Return response as string
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method
        );
        if (count($headers)) {
            $curl_options[CURLOPT_HTTPHEADER] = $headers;
        }
        if ($postfields) {
            $curl_options[CURLOPT_POSTFIELDS] = $postfields;
        }
        curl_setopt_array($curl, $curl_options);

        if ($get_response_headers) {
            // this function is called by curl for each header received
            curl_setopt($curl, CURLOPT_HEADERFUNCTION,
                function($ch, $response_header) use (&$response_headers) {
                    $len = strlen($response_header);
                    $response_header = explode(':', $response_header, 2);
                    if (count($response_header) < 2) // ignore invalid headers
                    return $len;

                    // $response_headers[strtolower(trim($response_header[0]))][] = trim($response_header[1]);
                    $response_headers[] = array( strtolower(trim($response_header[0])) => trim($response_header[1]) );

                    return $len;
                }
            );
        }

        // Capture start time
        $start_time = microtime(true);

        $response = curl_exec($curl);

        // Capture end time
        $end_time = microtime(true);
        $response_time = ($end_time - $start_time) * 1000; // Convert to milliseconds

        // Check for errors
        if (curl_errno($curl)) {
            $result = array( "result" => "error", "response" => 'Error:' . curl_error($curl) );
            sendSlackAlert(_CFG_NAME.'('._CFG_BASE.') - Error in API Call : '.$url, "notification");
            error_log( 'Error in API Call : '.$url.'- '.curl_error($curl) );
        } else {
            $httpcode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $size = curl_getinfo($curl, CURLINFO_SIZE_DOWNLOAD);

            $result = array( "result" => "success", "url" => $url, "method" => $method, "status" => $httpcode, "time" => $response_time, "bytes" => $size, "response" => $response );
            if ($get_request_headers) {
                $result["request_headers"] = $headers;
            }
            if ($get_response_headers) {
                $result["response_headers"] = $response_headers;
            }
        }

    } catch(Exception $e) {
        $result = array( "result" => "error", "response" => $e->getMessage() );
        sendSlackAlert(_CFG_NAME.'('._CFG_BASE.') - Failed API Call : '.$url, "notification");
        error_log( 'Failed API Call : '.$url.'- '.$e->getMessage() );
    }

    return $result;

}

/**
 * Call another app's API with a key/secret pair: exchange it at
 * {base}/apikey/token, then make the call with the token.
 *
 * DPoP (RFC 9449): the exchange carries a proof, so an app running the shared
 * modules binds the token to this process's key (Dpop::clientKey()), and the
 * call then carries `Authorization: DPoP` and a fresh proof covering the
 * token. A token copied from a log is useless without the key. A server that
 * does not bind (no cnf.jkt in the token) gets the token as Bearer, as before.
 */
function AuthAPICall($base, $key, $secret, $endpoint, $method, $content_type, $options = null) {

    $dpopKey = Dpop::clientKey();
    if ($dpopKey === null) {
        return array( "result" => "error", "response" => 'Unable to get token: this server cannot make a DPoP key' );
    }

    $tokenUrl = $base.'/apikey/token';
    $tokenOptions['postfields'] = array( "key" => $key, "secret" => $secret );
    $tokenOptions['headers'] = ['DPoP: '.Dpop::proof($dpopKey, 'POST', $tokenUrl)];

    $tokenResponse = APICall($tokenUrl, 'POST', 'text/plain', $tokenOptions);
    if ($tokenResponse['result'] == "error") {
        $response = array( "result" => "error", "response" => 'Unable to get token: '.$tokenResponse['response'] );
    } elseif ($tokenResponse['status'] != 200) {
        $response = array( "result" => "error", "response" => 'Unable to get token {Status = '.$tokenResponse['status'].') : '.$tokenResponse['response'] );
    } else {
        $token = trim($tokenResponse['response']);
        $url   = $base.'/'.$endpoint;

        // Adds the token to the caller's own headers, if any
        if (!$options) {
            $options = array();
        }
        if (!isset($options['headers'])) {
            $options['headers'] = array();
        }
        if (Dpop::boundThumbprint($token) !== null) {
            $options['headers'][] = 'Authorization: DPoP '.$token;
            $options['headers'][] = 'DPoP: '.Dpop::proof($dpopKey, $method, $url, $token);
        } else {
            $options['headers'][] = 'Authorization: Bearer '.$token;
        }
        $response = APICall($url, $method, $content_type, $options);
    }
    return $response;

}
