/* **************************************************** 
    router.php - Version 3.5.0
*******************************************************
    The router is initialized with a Content Type
      json/text/html/none/void

    json/text/html - Used for API calls, where a value is expected to be returned by the called function, and the response is expected to be formatted by the router, in a standard way
    none - Used for Web page routing where no value is expected to be returned, but rather html code is expected to be sent as a response, by the called function or script
    void - Used for backward compatibility when the formatting, including headers and responses were handled by the called function

    text - Content-Type: text/plain - If the calling function doesn't have a return value, true is returned. Non-matches return a text 404 message
    html - Content-Type: text/html - If the calling function doesn't have a return value, true is returned. Non-matches return an html 404 page
    json - Content-Type: application/json - If the calling function doesn't have a return value, true is returned as a json string. Non-matches return a json 404 object
           If the value returned is not a json object, it is encapsulated as one
    none - means scripts are just executed, with a return value of true/false and Content-Type: text/plain. Non-matches return a text 404 message
    void means no additional action is taken by the router itself to enhance the response. 
           Each called function/method handles the headers and response. Non-matches return a text 404 message

    Regardless of how the router is initialized, each route's response type can be overriden by using a prefix. Ex. json::

    The content type will also determine if headers are set and which headers will be set.
    If type = void is chosen, no headers will be set by the router. Each function/method call will be responsible for any headers.

    Standard 404.php for html responses and 404json.php for json responses are provided and can be customized if needed.
    The json error pages (400/401/401expired/403/404) answer {"message": "...", "code": "<status>"} - the same
    body as an AppResponse failure. Before 3.3.0 they also sent `success` and `msg`; clients branch on the HTTP status.

    Route parameters:

    A route part written :name matches exactly one URL segment, and its value is passed wherever the
    destination names :name. A route matches only a URL with the same number of segments.
        'GET::files/:id'           => 'controllers/files.php::Files->get(:id)'

    Since 3.4.0, the LAST part may be written :name* - a trailing catch-all. It matches zero or more
    remaining segments and passes them as one value joined with / ('' when there are none). The
    destination names it without the star.
        'GET::view/:slug/:path*'   => 'controllers/view.php::View->file(:slug, :path)'
            view/demo                  -> ('demo', '')
            view/demo/css/site.css     -> ('demo', 'css/site.css')
    Each segment is urldecoded, as with :name, so the value may contain '..' or an encoded '/': a
    handler that turns it into a file path must reject those itself. A * anywhere but the last part
    is an ordinary parameter name. Routes are tried in the order written within a class, so list a
    catch-all after the more specific routes it would otherwise shadow.

    5 calling methods:
    
    a - As a php script file. The file is required
    b - A function call - Loose function in a php script file. call_user_func_array is called with the function
    c - A method call belonging to a Class in a php script file. call_user_func_array is called with the mrthod
    d - A static method call for a method call belonging to a Class in a php script file. Direct call is made
    e - A instantiated method call for a method call belonging to a Class in a php script file. The class is first instantiated and then the method is called.

    Gates and limits (3.5.0):

    The PUBLIC class may declare two more keys. Every route they name must be one of its own routes;
    any other class declaring them is refused.

        'public' => [
            'type'   => 'json',
            'gates'  => ['docs-2026' => ['GET::instructions', 'GET::help']],   // password => the routes it opens
            'limits' => ['POST::apikey/token', 'POST::auth/login' => [5, 900]], // routes that check credentials
            'routes' => [ ... ],
        ]

    gates  - Light protection (crawlers, pages not ready yet), not for secrets: the password is written
             here, and changing it here is how it is changed. A gated route answers errors/gate.php (401)
             until the browser holds the gate's cookie. The form posts back to the page's own URL with the
             field `_gate`; a right password sets the cookie (12 hours, name and value derived from the
             password, so a new password ends the old cookies) and redirects 303 to the same URL. A project
             may restyle the form with its own gate.php in its base directory. See gate.php.
    limits - Each 401 a limited route answers is a failed attempt by this caller (modules/attempts.php,
             table sec_attempts). A caller with too many is answered 429 with Retry-After, and the handler
             does not run. [failures, seconds] per route; a bare key takes 10 per 15 minutes, or
             _CFG_ATTEMPTS_LIMIT and _CFG_ATTEMPTS_WINDOW. Failures expire with their window; a success
             does not clear them. Per caller only, never for everyone at once. Wrong gate passwords are
             failed attempts too. Without modules/attempts.php, or its table, nothing is limited.
             Each row of sec_attempts names the scope (the route key, or "gate " and the gate's routes) and
             the caller's IP; deleting a caller's rows lets it in again before its window ends.
             Attempts::purge() deletes windows older than a day: call it from a daily job (Medea:
             cli/housekeeping.php). Attempts::stale() counts rows older than two days, for a health check.

    Authentication after matching (3.5.0):

    With Auth 2.3.0, public/index.php only creates and configures Auth:
        $auth = new Auth();
        $auth->sources = Auth::SOURCES_ALL;     // a website; Auth::SOURCES_BEARER for an API
    and the router calls $auth->authenticateRoute($routeKey) once the route is matched, before gates,
    limits and route classes. Auth::NO_BOOTSTRAP_ROUTES (POST::auth/logout, GET::token-exchange) skip
    the refresh-cookie bootstrap; before 3.5.0 each index.php matched those paths itself. A project
    that still calls checkAuthentication() or checkBearerToken() in index.php leaves $sources null and
    works as before.

    Authorization:

    If endpoints require authorization (via JWT tokens), the Auth class in the token.php file should be used.
        $auth = new Auth();
    The JWT token is acquired and checked via the checkBearerToken method
        $auth->checkBearerToken();
    It must then be passed to the router via:
        $router->auth = $auth;
    When authorization is enabled, two sets of endpoint arrays can be passed to the router->go method. 
    The first will contain all endpoints that DO NOT require authorization (Public endpoints).
    The second array will contain the meths that DO require authorization (Private endpoints).

    There are two main mechanisms to obtain JWT tokens. 
    One is direct calls to the API with apikey/token to obtain a bearer token.
    The other is via SSO, using a redirection mechanism to "log in". 
    Direct calls should be used for internal server calss such as APIS.
    SSO should be used exclusively for experiences that are initiated by a human, in which the human will provede both the password and the 2FA in order to authenticate.
    Direct routing calls are provided by this router to allow the SSO mechanism to redirect to the original URL once authenticated.
    These direct router calls via the go fucntion should ONLY be used by this redirection mechanism, although technically they could be used otherwise.

    Logging:

    If endpoints require logging, the logs.php module should be enabled, and the appLog variable set.
        $appLog = new AppLog();
    Logging routes should be turned on.
        $appLog->routes = true;
    It must then be passed to the router via:
        $router->appLog = $appLog;

    Debugging:

    Debugging can be turned on  and should only be turned on in staging environments or during debugging sessions. 
    Live production should normally not have debugging turned on.
    To tuen on debuggind, set the corresponding proerty of the router class:
        $router->debug = true;
    When turned on, logged errors that ocurr during calls that result in 400, 403, 401, or 401-EXP reponses, 
    will also be returned as part of the response in the Error-Log header.

    Improvements: 

    Allow for the possibility of returning a response code from the called function - This has been implemented

    Create a function that checks routes for duplicates, mismatched, syntax
    Allow for the possibility of all routes being checked and the best possible one chosen, instead of choosng in alphabetical order

    New Tests - loose case, authorization redirection, variables as part of destination scripts/functions, token refresh
 *************************************************** */

/* **************************************************** 
    HTTP Codes for AppResponse Class
*******************************************************

# HTTP Response Codes Reference

This document provides a comprehensive list of HTTP response status codes, what they mean, and when they should be used.  
Organized by category (1xx–5xx).

---

## 🟦 1xx — Informational Responses

| Code | Meaning | When to Use |
|------|----------|-------------|
| **100 Continue** | Client should continue sending the request body. | When using `Expect: 100-continue` before sending large payloads. |
| **101 Switching Protocols** | Server agrees to switch protocols. | When upgrading from HTTP to WebSocket or another protocol. |
| **102 Processing** | Server has received and is processing the request. | Used in WebDAV or long-running API tasks. |
| **103 Early Hints** | Sends preliminary headers before the final response. | Used to preload linked resources (`Link` headers). |

---

## 🟩 2xx — Success Responses

| Code | Meaning | When to Use |
|------|----------|-------------|
| **200 OK** | Request succeeded. | Default success for GET, PUT, or POST returning content. |
| **201 Created** | Resource successfully created. | After a POST that creates a new database record or file. |
| **202 Accepted** | Request accepted but not yet processed. | For async or background jobs. |
| **203 Non-Authoritative Information** | Data modified by a proxy. | Rare, signals transformed content. |
| **204 No Content** | Success with no response body. | After DELETE or PUT when there’s nothing to return. |
| **205 Reset Content** | Client should reset form/view. | After a successful form submission. |
| **206 Partial Content** | Partial GET request succeeded. | Used in range requests for files or media. |
| **207 Multi-Status** | Multiple sub-statuses. | WebDAV multiple operations. |
| **208 Already Reported** | Avoids repeating information. | WebDAV specific. |
| **226 IM Used** | Response is a delta update. | Very rare; delta encoding. |

---

## 🟨 3xx — Redirection Responses

| Code | Meaning | When to Use |
|------|----------|-------------|
| **300 Multiple Choices** | Multiple possible resources. | When multiple formats or languages exist. |
| **301 Moved Permanently** | Resource permanently moved. | Permanent URL changes; search engines update links. |
| **302 Found** | Temporarily moved. | Temporary redirects (though 307 is better). |
| **303 See Other** | Redirect to another URL using GET. | After POST for confirmation pages. |
| **304 Not Modified** | Resource not changed. | Used with cache validation headers. |
| **307 Temporary Redirect** | Temporarily moved; keep HTTP method. | For temporary redirects preserving POST. |
| **308 Permanent Redirect** | Permanently moved; keep HTTP method. | Similar to 301 but keeps method and body. |

---

## 🟥 4xx — Client Error Responses

| Code | Meaning | When to Use |
|------|----------|-------------|
| **400 Bad Request** | Invalid syntax or parameters. | Missing fields, malformed JSON, invalid query string. |
| **401 Unauthorized** | Authentication required. | Missing or invalid `Authorization` header. |
| **402 Payment Required** | Reserved for future use. | Rare; sometimes for paid APIs. |
| **403 Forbidden** | Authenticated but not authorized. | User lacks permission even if logged in. |
| **404 Not Found** | Resource doesn’t exist. | Invalid endpoint or ID. |
| **405 Method Not Allowed** | HTTP method not supported. | Sending POST to a GET-only route. |
| **406 Not Acceptable** | Resource can’t return requested type. | Content negotiation issues. |
| **407 Proxy Authentication Required** | Proxy authentication needed. | In proxy environments. |
| **408 Request Timeout** | Client took too long. | Server timed out waiting for data. |
| **409 Conflict** | Request conflicts with resource state. | Duplicate record or concurrent update. |
| **410 Gone** | Resource permanently removed. | Intentionally deleted content. |
| **411 Length Required** | Missing `Content-Length` header. | Required for uploads. |
| **412 Precondition Failed** | Precondition headers not met. | `If-Match` version mismatch. |
| **413 Payload Too Large** | Request body too large. | Upload exceeds limits. |
| **414 URI Too Long** | Request URI too long. | Overly long query strings. |
| **415 Unsupported Media Type** | Server can’t handle format. | Sending XML where JSON is expected. |
| **416 Range Not Satisfiable** | Invalid range header. | Requesting bytes outside file bounds. |
| **417 Expectation Failed** | `Expect` header not supported. | Related to `Expect: 100-continue`. |
| **418 I’m a Teapot** ☕ | Joke code from RFC 2324. | For fun only. |
| **422 Unprocessable Entity** | Semantically invalid request. | Validation errors in APIs. |
| **423 Locked** | Resource locked. | WebDAV or concurrency control. |
| **424 Failed Dependency** | Dependent request failed. | WebDAV. |
| **425 Too Early** | Request too early to process. | Prevent replay attacks. |
| **426 Upgrade Required** | Must use another protocol. | HTTP to HTTPS upgrades. |
| **428 Precondition Required** | Conditions required. | Prevent race conditions. |
| **429 Too Many Requests** | Rate limit exceeded. | Used for API throttling. |
| **431 Request Header Fields Too Large** | Headers too large. | Oversized cookies or headers. |
| **451 Unavailable For Legal Reasons** | Blocked by law. | DMCA or censorship cases. |

---

## ⬛ 5xx — Server Error Responses

| Code | Meaning | When to Use |
|------|----------|-------------|
| **500 Internal Server Error** | Generic server failure. | Fallback for unhandled exceptions. |
| **501 Not Implemented** | Method not supported. | Unimplemented API feature. |
| **502 Bad Gateway** | Invalid response from upstream. | Proxy or load balancer errors. |
| **503 Service Unavailable** | Temporarily down or overloaded. | Maintenance or rate limiting. |
| **504 Gateway Timeout** | Upstream timed out. | Proxy waiting on backend. |
| **505 HTTP Version Not Supported** | Unsupported HTTP version. | Obsolete client version. |
| **506 Variant Also Negotiates** | Configuration error. | Rarely used. |
| **507 Insufficient Storage** | Server out of storage. | WebDAV or limited systems. |
| **508 Loop Detected** | Infinite loop in processing. | WebDAV recursion errors. |
| **510 Not Extended** | Missing required extensions. | Requires additional server parameters. |
| **511 Network Authentication Required** | Network login needed. | Captive portals (Wi-Fi logins). |

---

## 📘 Notes
- Codes **2xx** = success.  
- Codes **4xx** = client-side error.  
- Codes **5xx** = server-side error.  
- Codes **3xx** = redirect responses.  
- Codes **1xx** = informational.  

---

© 2025 — HTTP Status Code Reference


 *************************************************** */
