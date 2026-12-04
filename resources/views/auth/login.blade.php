<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f3f4f6; display: flex;
               align-items: center; justify-content: center; min-height: 100dvh; margin: 0; padding: 16px; box-sizing: border-box; }
        .card { background: #fff; padding: 32px 24px; width: 100%; max-width: 360px; border-radius: 8px;
                box-shadow: 0 4px 14px rgba(0,0,0,.1); }
        h2 { margin: 0 0 20px; text-align: center; }
        label { display: block; margin: 12px 0 4px; font-size: 14px; }
        input[type=email], input[type=password] { width: 100%; padding: 10px;
                border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-size: 16px; }
        .remember { margin-top: 12px; font-size: 14px; }
        button { width: 100%; margin-top: 18px; padding: 10px; background: #2563eb;
                 color: #fff; border: 0; border-radius: 4px; cursor: pointer; font-size: 15px; }
        .error { color: #dc2626; font-size: 13px; margin-top: 4px; }
    </style>
</head>
<body>
    <div class="card">
        <h2>Login</h2>
        <form method="POST" action="{{ route('login.submit') }}">
            @csrf

            <label for="email">Email</label>
            <input type="email" id="email" name="email" value="{{ old('email') }}" required autofocus>
            @error('email') <div class="error">{{ $message }}</div> @enderror

            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
            @error('password') <div class="error">{{ $message }}</div> @enderror

            <div class="remember">
                <label><input type="checkbox" name="remember"> Remember me</label>
            </div>

            <button type="submit">Sign in</button>
        </form>
    </div>
</body>
</html>