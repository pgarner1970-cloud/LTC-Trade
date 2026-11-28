<?php
require_once __DIR__.'/portal_auth.php';
require_once __DIR__.'/../app/Services/AccountSecurity.php';
function security_field(string $name): string { $v=$_POST[$name]??'';return is_string($v)?$v:''; }
function security_csrf(): string {if(!is_string($_SESSION['account_security_csrf']??null))$_SESSION['account_security_csrf']=bin2hex(random_bytes(32));return $_SESSION['account_security_csrf'];}
function security_csrf_valid(): bool {return hash_equals(security_csrf(),security_field('csrf'));}
function security_rate(string $action,string $identity,int $ipMax,int $identityMax,int $seconds=900): bool {return AccountSecurity::rate(\App\Db\Db::pdo(),$action,(string)($_SERVER['REMOTE_ADDR']??'unknown'),$identity,$ipMax,$identityMax,$seconds);}
function security_h($s): string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function security_mail(string $email,string $subject,string $body): bool {
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))return false;
    try{return mail($email,$subject,$body,"From: LTC Tyres <no-reply@tyres4sale.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n");}catch(Throwable $e){return false;}
}
function security_forget_session(): void {$_SESSION=[];if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
