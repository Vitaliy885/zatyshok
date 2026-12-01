/** @type {import('tailwindcss').Config} */
module.exports = {
    // Tailwind сканує ці файли і додає в CSS лише класи, які в них використовуються
    content: ['./*.php'],
    // Класи, що складаються в PHP динамічно (сканер їх не бачить)
    safelist: ['lg:grid-cols-1', 'lg:grid-cols-2', 'lg:grid-cols-3', 'lg:grid-cols-4'],
    theme: {
        extend: {
            fontFamily: {
                sans: ['Inter', 'ui-sans-serif', 'system-ui', 'sans-serif'],
                heading: ['Montserrat', 'sans-serif'],
            },
        },
    },
};
