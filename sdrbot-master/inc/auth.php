<?php

if (basename(__FILE__) === basename($_SERVER["SCRIPT_FILENAME"] ?? "")) {
    http_response_code(403);
    exit("Forbidden");
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Sama seperti test/adduser.php: password di-hash dengan Argon2id.
const AUTH_PASSWORD_ALGO = PASSWORD_ARGON2ID;

function h(?string $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function redirect(string $path): void {
    header("Location: " . $path);
    exit;
}

function script_base_path(): string {
    $script = str_replace("\\", "/", (string)($_SERVER["SCRIPT_NAME"] ?? ""));
    $dir = str_replace("\\", "/", dirname($script));
    $dir = rtrim($dir, "/");
    return in_array($dir, ["", ".", "/"], true) ? "" : $dir;
}

function app_url(string $file): string {
    return script_base_path() . "/" . ltrim($file, "/");
}

function app_base_url(): string {
    $base = script_base_path();
    return $base === "" ? "/" : $base . "/";
}

function authenticate_user(PDO $pdo, string $email, string $password): ?array {
    $stmt = $pdo->prepare("SELECT id, name, real_name, email, password, role FROM users WHERE email = :email LIMIT 1");
    $stmt->execute([":email" => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, (string)$user["password"])) {
        return null;
    }

    if (password_needs_rehash((string)$user["password"], AUTH_PASSWORD_ALGO)) {
        $newHash = password_hash($password, AUTH_PASSWORD_ALGO);
        $update = $pdo->prepare("UPDATE users SET password = :password WHERE id = :id");
        $update->execute([
            ":password" => $newHash,
            ":id" => $user["id"],
        ]);
    }

    return [
        "id" => (int)$user["id"],
        "name" => (string)$user["name"],
        "real_name" => (string)$user["real_name"],
        "email" => (string)$user["email"],
        "role" => (string)$user["role"],
    ];
}

function csrf_token(): string {
    if (empty($_SESSION["csrf_token"]) || !is_string($_SESSION["csrf_token"])) {
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
    }
    return $_SESSION["csrf_token"];
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function verify_csrf(): void {
    $token = $_POST["_csrf"] ?? "";
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit("CSRF token tidak valid. Muat ulang halaman.");
    }
}

function login_user(array $user): void {
    session_regenerate_id(true);
    unset($_SESSION["csrf_token"]);
    $_SESSION["auth"] = [
        "id" => (int)$user["id"],
        "name" => (string)$user["name"],
        "real_name" => (string)$user["real_name"],
        "email" => (string)$user["email"],
        "role" => (string)$user["role"],
    ];
}

function current_user(): ?array {
    $auth = $_SESSION["auth"] ?? null;
    return is_array($auth) ? $auth : null;
}

function has_role(array $user, array $roles): bool {
    return in_array((string)$user["role"], $roles, true);
}

function logout_user(): void {
    unset($_SESSION["auth"], $_SESSION["csrf_token"]);
    session_regenerate_id(true);
}

function role_label(string $role): string {
    return match ($role) {
        "adm" => "Administrator",
        "usr" => "Ahli",
        default => "User",
    };
}
