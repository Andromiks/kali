import React, { useState, useEffect } from 'react';
import { BrowserRouter as Router, Routes, Route, Navigate } from 'react-router-dom';
import { Toaster } from 'react-hot-toast';
import { motion } from 'framer-motion';
import './App.css';

// Components
import Sidebar from './components/Sidebar';
import Dashboard from './components/Dashboard/Dashboard';
import TaskManager from './components/Tasks/TaskManager';
import MemoryBrowser from './components/Memory/MemoryBrowser';
import IntelligencePanel from './components/Intelligence/IntelligencePanel';
import SystemStatus from './components/System/SystemStatus';

// Services
import { useWebSocket } from './hooks/useWebSocket';
import { apiClient } from './services/api';

function App() {
  const [currentPage, setCurrentPage] = useState('dashboard');
  const [systemStatus, setSystemStatus] = useState(null);
  const { connected, connectWebSocket } = useWebSocket();

  useEffect(() => {
    // Load system status on app start
    loadSystemStatus();
    
    // Initialize WebSocket connection
    connectWebSocket();
  }, []);

  const loadSystemStatus = async () => {
    try {
      const status = await apiClient.get('/system/status');
      setSystemStatus(status.data);
    } catch (error) {
      console.error('Failed to load system status:', error);
    }
  };

  const renderCurrentPage = () => {
    switch (currentPage) {
      case 'dashboard':
        return <Dashboard />;
      case 'tasks':
        return <TaskManager />;
      case 'memory':
        return <MemoryBrowser />;
      case 'intelligence':
        return <IntelligencePanel />;
      case 'system':
        return <SystemStatus />;
      default:
        return <Dashboard />;
    }
  };

  return (
    <div className="flex h-screen bg-gray-900 text-white">
      {/* Sidebar */}
      <Sidebar 
        currentPage={currentPage} 
        setCurrentPage={setCurrentPage}
        systemStatus={systemStatus}
      />

      {/* Main Content */}
      <div className="flex-1 flex flex-col">
        {/* Header */}
        <header className="bg-gray-800 border-b border-gray-700 px-6 py-4">
          <motion.div
            initial={{ opacity: 0, y: -20 }}
            animate={{ opacity: 1, y: 0 }}
            className="flex justify-between items-center"
          >
            <h1 className="text-2xl font-bold text-white">
              🤖 Intelligent Dashboard
            </h1>
            <div className="flex items-center space-x-4">
              {/* Connection Status */}
              <div className="flex items-center space-x-2">
                <div className={`w-3 h-3 rounded-full ${
                  connected ? 'bg-green-500' : 'bg-red-500'
                }`} />
                <span className="text-sm text-gray-300">
                  {connected ? 'Connected' : 'Disconnected'}
                </span>
              </div>
              
              {/* System Health Indicator */}
              {systemStatus && (
                <div className="px-3 py-1 bg-green-600 rounded-full text-sm">
                  All Systems Operational
                </div>
              )}
            </div>
          </motion.div>
        </header>

        {/* Main Content Area */}
        <main className="flex-1 overflow-hidden">
          <motion.div
            key={currentPage}
            initial={{ opacity: 0, x: 20 }}
            animate={{ opacity: 1, x: 0 }}
            transition={{ duration: 0.3 }}
            className="h-full p-6"
          >
            {renderCurrentPage()}
          </motion.div>
        </main>
      </div>

      {/* Toast Notifications */}
      <Toaster
        position="top-right"
        toastOptions={{
          duration: 4000,
          style: {
            background: '#1f2937',
            color: '#fff',
          },
        }}
      />
    </div>
  );
}

export default App;