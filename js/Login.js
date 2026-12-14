const usernameInput = document.getElementById('username');
const passwordInput = document.getElementById('password');
const togglePasswordBtn = document.getElementById('togglePassword');
const loginForm = document.getElementById('loginForm');
const submitBtn = document.getElementById('submitBtn');

const usernameWrapper = document.getElementById('usernameWrapper');
const passwordWrapper = document.getElementById('passwordWrapper');
const usernameError = document.getElementById('usernameError');
const passwordError = document.getElementById('passwordError');

function showError(inputWrapper, errorElement, message) {
    inputWrapper.classList.add('input-error');
    errorElement.textContent = message;
    errorElement.style.display = 'block';
}

function clearError(inputWrapper, errorElement) {
    inputWrapper.classList.remove('input-error');
    errorElement.textContent = '';
    errorElement.style.display = 'none';
}

usernameInput.addEventListener('input', () => clearError(usernameWrapper, usernameError));
passwordInput.addEventListener('input', () => clearError(passwordWrapper, passwordError));

togglePasswordBtn.addEventListener('click', () => {
    const isHidden = passwordInput.getAttribute('type') === 'password';
    passwordInput.setAttribute('type', isHidden ? 'text' : 'password');
    togglePasswordBtn.classList.toggle('show-password', isHidden);
});

function validatePassword(v) {
    if (v.length < 8) return 'Password must be at least 8 characters.';
    if (!/[A-Za-z]/.test(v) || !/\d/.test(v)) return 'Use at least one letter and one number.';
    return '';
}

loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();

    let isValid = true;
    const emailValue = usernameInput.value.trim().toLowerCase();
    const passwordValue = passwordInput.value;

   const miuEmailRegex = /^[a-zA-Z]+[a-zA-Z0-9._-]*@miuegypt\.edu\.eg$/;

    if (!emailValue) {
        showError(usernameWrapper, usernameError, 'Please enter your MIU email.');
        isValid = false;
    } else if (!miuEmailRegex.test(emailValue)) {
        showError(usernameWrapper, usernameError, 'Invalid email format. Use organization email.');
        isValid = false;
    } else {
        clearError(usernameWrapper, usernameError);
    }

    const passwordErrorMessage = validatePassword(passwordValue);
    if (passwordErrorMessage) {
        showError(passwordWrapper, passwordError, passwordErrorMessage);
        isValid = false;
    } else {
        clearError(passwordWrapper, passwordError);
    }

    if (!isValid) return;

    submitBtn.disabled = true;

    try {
        const response = await fetch('../api/auth.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'login',
                email: emailValue,
                password: passwordValue
            })
        });

        const data = await response.json();

        if (!data.success) {
            if (data.message && data.message.toLowerCase().includes('password')) {
                showError(passwordWrapper, passwordError, data.message);
            } else {
                showError(usernameWrapper, usernameError, data.message || 'Login failed.');
            }
            submitBtn.disabled = false;
            return;
        }

        localStorage.setItem('campusLensCurrentUser', JSON.stringify(data.user));
        window.location.href = data.redirect;
    } catch (error) {
        showError(usernameWrapper, usernameError, 'Server connection error. Make sure XAMPP Apache is running.');
        submitBtn.disabled = false;
    }
});