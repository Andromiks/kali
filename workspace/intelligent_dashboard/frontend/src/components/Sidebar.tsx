import React from 'react';
import { motion } from 'framer-motion';
import {
  HomeIcon,
  CheckCircleIcon,
  DocumentTextIcon,
  LightBulbIcon,
  CpuChipIcon,
  Bars3Icon,
  XMarkIcon
} from '@heroicons/react/24/outline';

interface SidebarProps {
  currentPage: string;
  setCurrentPage: (page: string) => void;
  systemStatus: any;
}

const menuItems = [
  { id: 'dashboard', name: 'Dashboard', icon: HomeIcon },
  { id: 'tasks', name: 'Task Manager', icon: CheckCircleIcon },
  { id: 'memory', name: 'Memory Browser', icon: DocumentTextIcon },
  { id: 'intelligence', name: 'Intelligence', icon: LightBulbIcon },
  { id: 'system', name: 'System Status', icon: CpuChipIcon },
];

const Sidebar: React.FC<SidebarProps> = ({ currentPage, setCurrentPage, systemStatus }) => {
  return (
    <motion.div
      initial={{ x: -250 }}
      animate={{ x: 0 }}
      className="w-64 bg-gray-800 border-r border-gray-700 flex flex-col"
    >
      {/* Logo/Header */}
      <div className="p-6 border-b border-gray-700">
        <div className="flex items-center space-x-3">
          <div className="w-10 h-10 bg-gradient-to-r from-blue-500 to-purple-600 rounded-lg flex items-center justify-center">
            <span className="text-white font-bold text-xl">🤖</span>
          </div>
          <div>
            <h2 className="text-white font-bold">Intelligent</h2>
            <p className="text-gray-400 text-sm">Dashboard v1.0</p>
          </div>
        </div>
      </div>

      {/* Navigation Menu */}
      <nav className="flex-1 p-4">
        <ul className="space-y-2">
          {menuItems.map((item) => {
            const Icon = item.icon;
            const isActive = currentPage === item.id;
            
            return (
              <li key={item.id}>
                <motion.button
                  whileHover={{ scale: 1.02 }}
                  whileTap={{ scale: 0.98 }}
                  onClick={() => setCurrentPage(item.id)}
                  className={`w-full flex items-center space-x-3 px-4 py-3 rounded-lg transition-all duration-200 ${
                    isActive
                      ? 'bg-blue-600 text-white'
                      : 'text-gray-300 hover:bg-gray-700 hover:text-white'
                  }`}
                >
                  <Icon className="w-5 h-5" />
                  <span className="font-medium">{item.name}</span>
                </motion.button>
              </li>
            );
          })}
        </ul>
      </nav>

      {/* System Status at Bottom */}
      {systemStatus && (
        <div className="p-4 border-t border-gray-700">
          <div className="space-y-2">
            <div className="flex justify-between text-sm">
              <span className="text-gray-400">Memory System</span>
              <span className="text-green-400">Active</span>
            </div>
            <div className="flex justify-between text-sm">
              <span className="text-gray-400">AI Engine</span>
              <span className="text-green-400">Enhanced</span>
            </div>
            <div className="flex justify-between text-sm">
              <span className="text-gray-400">WebSocket</span>
              <span className={systemStatus.websockets > 0 ? 'text-green-400' : 'text-red-400'}>
                Connected
              </span>
            </div>
          </div>
        </div>
      )}
    </motion.div>
  );
};

export default Sidebar;