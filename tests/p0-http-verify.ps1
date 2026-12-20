$base = "http://127.0.0.1:8123"
$pass = 0
$fail = 0
function Check($name, $cond) {
  if ($cond) { $script:pass++; Write-Output "PASS $name" }
  else { $script:fail++; Write-Output "FAIL $name" }
}
function GetResp($url, $method, $body, $ctype) {
  try {
    if ($method -eq "POST") {
      $r = Invoke-WebRequest -Uri $url -Method POST -Body $body -ContentType $ctype -UseBasicParsing -TimeoutSec 10 -MaximumRedirection 0 -ErrorAction Stop
    } else {
      $r = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 10 -MaximumRedirection 0 -ErrorAction Stop
    }
    return @{ code = [int]$r.StatusCode; text = [string]$r.Content }
  } catch {
    $resp = $_.Exception.Response
    if ($resp -ne $null) {
      return @{ code = [int]$resp.StatusCode; text = "" }
    }
    return @{ code = 0; text = "" }
  }
}

# S-01: 首页 eval payload 篡改不应放行
$r1 = GetResp "$base/" "POST" "auth_code_robot_x=1&auth_code_expression_robot_x=1;system(id)&auth_code_signature=deadbeef" "application/x-www-form-urlencoded"
Check "eval payload not granted (not 302)" ($r1.code -ne 302)

# S-04: 匿名访问后台端点应被拦截
foreach ($p in @("/admin/user/select/index.php", "/admin/callpasswordupdate.php", "/admin/plugin/call/smtp.php")) {
  $r = GetResp "$base$p" "GET" $null $null
  Check "admin endpoint blocked: $p" ($r.code -ne 200)
}

# S-05: 任意文件包含 payload 不应泄露 config.php
$r2 = GetResp "$base/console/login.php" "POST" "redirect=../../config.php" "application/x-www-form-urlencoded"
Check "LFI blocked (no db_user leak)" ($r2.text -notmatch "555555")

Write-Output ""
Write-Output "TOTAL=$($pass+$fail) PASS=$pass FAIL=$fail"
if ($fail -gt 0) { exit 1 }
