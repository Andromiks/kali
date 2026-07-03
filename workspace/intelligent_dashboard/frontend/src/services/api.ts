import axios from 'axios';

const api = axios.create({
  baseURL: 'http://localhost:8000/api/v1',
  timeout: 10000,
  headers: {
    'Content-Type': 'application/json',
  },
});

// Request interceptor
api.interceptors.request.use(
  (config) => {
    console.log('API Request:', config.method?.toUpperCase(), config.url);
    return config;
  },
  (error) => {
    console.error('API Request Error:', error);
    return Promise.reject(error);
  }
);

// Response interceptor
api.interceptors.response.use(
  (response) => {
    console.log('API Response:', response.status, response.config.url);
    return response;
  },
  (error) => {
    console.error('API Response Error:', error.response?.status, error.response?.data);
    throw error;
  }
);

export const apiClient = {
  // Tasks
  getTasks: (params = {}) => api.get('/tasks', { params }),
  createTask: (taskData) => api.post('/tasks', taskData),
  updateTask: (id, taskData) => api.put(`/tasks/${id}`, taskData),
  deleteTask: (id) => api.delete(`/tasks/${id}`),
  completeTask: (id) => api.post(`/tasks/${id}/complete`),

  // Memory
  searchMemory: (query, params = {}) => 
    api.get('/memory/search', { params: { q: query, ...params } }),
  createMemoryRecord: (memoryData) => api.post('/memory', memoryData),

  // Master Profile
  getMasterProfile: () => api.get('/master/profile'),
  
  // Intelligence
  getInsights: () => api.get('/intelligence/insights'),

  // Chat
  sendMessage: (messageData) => api.post('/chat', messageData),

  // System
  getSystemStatus: () => api.get('/system/status'),
  getAnalytics: () => api.get('/analytics/overview'),
};

export default api;