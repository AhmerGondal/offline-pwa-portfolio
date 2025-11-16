Start-Process powershell -ArgumentList "php -S 127.0.0.1:8080 -t webroot"
Start-Process powershell -ArgumentList "php -S 127.0.0.1:8090 -t server"
Write-Host "Serving webroot on :8080 and server on :8090"
