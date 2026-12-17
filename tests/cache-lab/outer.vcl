vcl 4.1;
backend default { .host = "127.0.0.1"; .port = "18096"; }
sub vcl_recv {
    if (req.url == "/uncached/" && req.http.Accept ~ "application/xml") { return (pass); }
    if (req.url !~ "^/(loginpage|quoted|headers|reused|healthy|runcloud|uncached|late|masked|split|off|mixed|broken|deflated|brotli|zstandard)/$") { return (pass); }
}
sub vcl_deliver {
    if (obj.hits > 0) { set resp.http.X-VC-Cache = "HIT"; }
    else { set resp.http.X-VC-Cache = "MISS"; }
}
