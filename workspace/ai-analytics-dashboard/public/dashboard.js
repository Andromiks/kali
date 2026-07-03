document.addEventListener('DOMContentLoaded', function() {
    // Initialize metrics
    updateMetrics();
    
    // Set up Chart.js
    const ctx = document.getElementById('toolUsageChart').getContext('2d');
    const toolUsageChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: ['Nmap', 'Wireshark', 'Metasploit', 'John the Ripper', 'Burp Suite'],
            datasets: [{
                label: 'Tool Usage Count',
                data: [45, 32, 58, 21, 37],
                backgroundColor: [
                    '#3498db', '#2ecc71', '#e74c3c', '#9b59b6', '#16a085'
                ]
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                y: {
                    beginAtZero: true
                }
            }
        }
    });

    // Mock real-time updates
    setInterval(updateMetrics, 5000);
});

function updateMetrics() {
    // Simulate dynamic metrics
    const activeScans = Math.floor(Math.random() * 5);
    const securityEvents = Math.floor(Math.random() * 15);
    const toolCount = document.querySelectorAll('#toolUsageChart > canvas').length;

    document.getElementById('activeScans').textContent = activeScans;
    document.getElementById('securityEvents').textContent = securityEvents;
    document.getElementById('toolUsage').textContent = `${toolCount} tools`;
}