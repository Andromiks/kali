import React, { useState, useEffect } from 'react';
import { motion } from 'framer-motion';
import {
  CheckCircleIcon,
  ClockIcon,
  DocumentTextIcon,
  LightBulbIcon,
  ArrowTrendingUpIcon,
  FireIcon
} from '@heroicons/react/24/outline';
import { apiClient } from '../../services/api';
import { useWebSocket } from '../../hooks/useWebSocket';
import toast from 'react-hot-toast';

interface DashboardProps {}

interface Stats {
  tasks: {
    total: number;
    completed: number;
    pending: number;
    in_progress: number;
    completion_rate: number;
  };
  memory: {
    total_records: number;
    categories: number;
  };
  activity: {
    total_sessions: number;
    recent_sessions: number;
  };
}

const Dashboard: React.FC<DashboardProps> = () => {
  const [stats, setStats] = useState<Stats | null>(null);
  const [loading, setLoading] = useState(true);
  const [recentTasks, setRecentTasks] = useState([]);
  const [intelligence, setIntelligence] = useState<any>(null);
  const { connected } = useWebSocket();

  useEffect(() => {
    loadDashboardData();
  }, []);

  const loadDashboardData = async () => {
    try {
      setLoading(true);
      
      // Load analytics and tasks in parallel
      const [analyticsRes, tasksRes, intelRes] = await Promise.all([
        apiClient.get('/analytics/overview'),
        apiClient.get('/tasks?limit=5'),
        apiClient.get('/intelligence/insights')
      ]);
      
      setStats(analyticsRes.data);
      setRecentTasks(tasksRes.data.tasks);
      setIntelligence(intelRes.data);
      toast.success('Dashboard data loaded successfully');
      
    } catch (error) {
      console.error('Failed to load dashboard data:', error);
      toast.error('Failed to load dashboard data');
    } finally {
      setLoading(false);
    }
  };

  const StatCard: React.FC<{
    title: string;
    value: string | number;
    subtitle?: string;
    icon: React.ComponentType<{ className?: string }>;
    color: string;
    trend?: string;
  }> = ({ title, value, subtitle, icon: Icon, color, trend }) => (
    <motion.div
      whileHover={{ scale: 1.02 }}
      className={`p-6 bg-gradient-to-br ${color} rounded-xl border border-gray-700`}
    >
      <div className="flex justify-between items-start">
        <div>
          <p className="text-gray-300 text-sm font-medium">{title}</p>
          <p className="text-3xl font-bold text-white mt-2">{value}</p>
          {subtitle && <p className="text-gray-400 text-sm mt-1">{subtitle}</p>}
        </div>
        <Icon className="w-8 h-8 text-white opacity-80" />
      </div>
      {trend && (
        <div className="mt-4 flex items-center text-sm">
          <ArrowTrendingUpIcon className="w-4 h-4 text-green-400 mr-1" />
          <span className="text-green-400">{trend}</span>
        </div>
      )}
    </motion.div>
  );

  if (loading) {
    return (
      <div className="flex items-center justify-center h-full">
        <div className="animate-spin rounded-full h-16 w-16 border-b-2 border-blue-500"></div>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      {/* Welcome Header */}
      <motion.div
        initial={{ opacity: 0, y: 20 }}
        animate={{ opacity: 1, y: 0 }}
        className="text-center py-8"
      >
        <h1 className="text-4xl font-bold bg-gradient-to-r from-blue-400 to-purple-500 bg-clip-text text-transparent">
          Welcome to Your Intelligent Dashboard
        </h1>
        <p className="text-gray-400 text-lg mt-2">
          {connected ? 'Real-time sync active' : 'Initializing connections...'}
        </p>
      </motion.div>

      {/* Statistics Grid */}
      {stats && (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
          <StatCard
            title="Total Tasks"
            value={stats.tasks.total}
            subtitle={`${stats.tasks.completion_rate.toFixed(1)}% completed`}
            icon={CheckCircleIcon}
            color="from-blue-500 to-blue-600"
            trend="+12% this week"
          />
          <StatCard
            title="Memory Records"
            value={stats.memory.total_records}
            subtitle={`${stats.memory.categories} categories`}
            icon={DocumentTextIcon}
            color="from-green-500 to-green-600"
            trend="Enhanced search active"
          />
          <StatCard
            title="Active Sessions"
            value={stats.activity.total_sessions}
            subtitle={`${stats.activity.recent_sessions} recent`}
            icon={FireIcon}
            color="from-purple-500 to-purple-600"
            trend="Real-time updates"
          />
          <StatCard
            title="AI Insights"
            value="Active"
            subtitle="Pattern recognition"
            icon={LightBulbIcon}
            color="from-yellow-500 to-yellow-600"
            trend="Intelligence enhanced"
          />
        </div>
      )}

      {/* Recent Activity and Intelligence */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Recent Tasks */}
        <motion.div
          initial={{ opacity: 0, x: -20 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-gray-800 rounded-xl p-6 border border-gray-700"
        >
          <div className="flex items-center justify-between mb-6">
            <h2 className="text-xl font-bold text-white">Recent Tasks</h2>
            <ClockIcon className="w-6 h-6 text-blue-400" />
          </div>
          
          {recentTasks.length > 0 ? (
            <div className="space-y-3">
              {recentTasks.map((task: any, index) => (
                <div
                  key={task.id}
                  className="flex items-center justify-between p-3 bg-gray-700 rounded-lg"
                >
                  <div>
                    <p className="text-white font-medium">{task.title}</p>
                    <p className="text-gray-400 text-sm">{task.status}</p>
                  </div>
                  <div className={`px-3 py-1 rounded-full text-xs ${
                    task.status === 'completed' ? 'bg-green-600 text-white' :
                    task.status === 'in_progress' ? 'bg-blue-600 text-white' :
                    'bg-gray-600 text-gray-300'
                  }`}>
                    {task.priority}
                  </div>
                </div>
              ))}
            </div>
          ) : (
            <p className="text-gray-400">No recent tasks</p>
          )}
        </motion.div>

        {/* Intelligence Panel */}
        <motion.div
          initial={{ opacity: 0, x: 20 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-gray-800 rounded-xl p-6 border border-gray-700"
        >
          <div className="flex items-center justify-between mb-6">
            <h2 className="text-xl font-bold text-white">AI Insights</h2>
            <LightBulbIcon className="w-6 h-6 text-yellow-400" />
          </div>
          
          {intelligence ? (
            <div className="space-y-4">
              <div>
                <h3 className="text-white font-semibold mb-2">Behavioral Patterns</h3>
                <div className="space-y-2">
                  {intelligence.behavioral_patterns?.slice(0, 3).map((pattern: string, index: number) => (
                    <div key={index} className="flex items-center text-sm">
                      <div className="w-2 h-2 bg-yellow-400 rounded-full mr-3"></div>
                      <span className="text-gray-300">{pattern}</span>
                    </div>
                  ))}
                </div>
              </div>
              
              <div>
                <h3 className="text-white font-semibold mb-2">Recent Actions</h3>
                <p className="text-gray-300 text-sm">
                  {intelligence.recent_actions?.length || 0} activities processed
                </p>
              </div>
              
              <div>
                <h3 className="text-white font-semibold mb-2">System Status</h3>
                <p className="text-green-400 text-sm">
                  {intelligence.memory_system_status}
                </p>
              </div>
            </div>
          ) : (
            <p className="text-gray-400">Intelligence system loading...</p>
          )}
        </motion.div>
      </div>

      {/* Quick Actions */}
      <motion.div
        initial={{ opacity: 0, y: 20 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-gradient-to-r from-blue-600 to-purple-600 rounded-xl p-6 border border-gray-700"
      >
        <h2 className="text-xl font-bold text-white mb-4">Quick Actions</h2>
        <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
          <button className="bg-white/10 hover:bg-white/20 text-white p-4 rounded-lg transition-all">
            <CheckCircleIcon className="w-6 h-6 mx-auto mb-2" />
            <span className="text-sm">New Task</span>
          </button>
          <button className="bg-white/10 hover:bg-white/20 text-white p-4 rounded-lg transition-all">
            <DocumentTextIcon className="w-6 h-6 mx-auto mb-2" />
            <span className="text-sm">Search Memory</span>
          </button>
          <button className="bg-white/10 hover:bg-white/20 text-white p-4 rounded-lg transition-all">
            <LightBulbIcon className="w-6 h-6 mx-auto mb-2" />
            <span className="text-sm">Get Insights</span>
          </button>
          <button className="bg-white/10 hover:bg-white/20 text-white p-4 rounded-lg transition-all">
            <FireIcon className="w-6 h-6 mx-auto mb-2" />
            <span className="text-sm">Sync Status</span>
          </button>
        </div>
      </motion.div>
    </div>
  );
};

export default Dashboard;